<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Delivery;
use App\Models\Flower;
use App\Models\FlowerPrice;
use App\Models\InventoryBatch;
use App\Models\InventoryReservation;
use App\Models\Order;
use App\Models\OrderHistory;
use App\Models\OrderItem;
use App\Models\SalesRecord;
use App\Models\User;
use App\Support\Money;
use App\Support\PresentationClient;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrderService
{
    public function __construct(private readonly DeliveryFeeService $deliveryFees) {}

    /** Create a pending order and reserve its stock in the same transaction. */
    public function store(array $input, User $actor, ?int $reviewedTotal = null, ?int $reviewedDeliveryFee = null): Order
    {
        $payload = $this->normalize($input);
        $key = strtolower($input['request_key']);
        $hash = hash('sha256', json_encode(['actor' => (int) $actor->id, ...$payload], JSON_THROW_ON_ERROR));

        try {
            return DB::transaction(function () use ($payload, $key, $hash, $actor, $reviewedTotal, $reviewedDeliveryFee): Order {
                $existing = Order::query()->where('request_key', $key)->first();

                if ($existing !== null) {
                    return $this->replay($existing, $hash);
                }

                $client = $this->lockClient($payload['client_id'], false, false);

                // A retry may have waited for the original transaction's account lock.
                $existing = Order::query()->where('request_key', $key)->lockForUpdate()->first();

                if ($existing !== null) {
                    return $this->replay($existing, $hash);
                }

                $this->assertClient($client, true);
                if ($reviewedTotal !== null && ((int) $client->user_id !== (int) $actor->id || $client->user->must_change_password)) {
                    $this->invalid('checkout', 'Sign in with your current customer credentials before placing this order.');
                }
                $flowers = $this->lockFlowers(array_keys($payload['items']));
                $lines = $this->lines($flowers, $payload['items'], collect());
                $this->assertAvailability($flowers, $payload['items'], identifyFlower: $reviewedTotal !== null);
                $deliveryFee = $this->deliveryFees->currentFee(lockForOrder: true);
                [$subtotal, $fee, $total] = $this->totals($lines, $payload['method'], $deliveryFee);
                if ($reviewedTotal !== null && $total !== $reviewedTotal) {
                    $this->invalid('review_total', 'Your order total changed to ₱'.Money::format($total).'. Review it and confirm again.');
                }
                if ($reviewedTotal !== null && $payload['method'] === 'Delivery' && $fee !== $reviewedDeliveryFee) {
                    $this->invalid('review_total', 'Your delivery fee changed. Review your order and confirm again.');
                }

                $order = Order::create([
                    'code' => 'TMP-'.Str::ulid(),
                    'request_key' => $key,
                    'request_hash' => $hash,
                    'client_id' => $client->id,
                    'client_code' => $client->code,
                    'client_name' => $client->user->name,
                    'client_email' => $client->user->email,
                    'method' => $payload['method'],
                    'address' => $payload['address'],
                    'notes' => $payload['notes'],
                    'status' => 'Pending',
                    'subtotal_cents' => $subtotal,
                    'fee_cents' => $fee,
                    'delivery_fee_snapshot_cents' => $deliveryFee,
                    'total_cents' => $total,
                    'stocked_out' => false,
                ]);

                $order->code = 'ORD-'.str_pad((string) $order->id, 3, '0', STR_PAD_LEFT);
                $order->save();

                $this->replaceItems($order, $lines);
                $this->syncHolds($order, $flowers, $payload['items']);
                $this->history($order, $actor, 'Order created.');

                return $order;
            }, 3);
        } catch (QueryException $exception) {
            if (in_array((int) ($exception->errorInfo[1] ?? 0), [1062, 19], true)) {
                $existing = Order::query()->where('request_key', $key)->first();

                if ($existing !== null) {
                    return $this->replay($existing, $hash);
                }
            }

            throw $exception;
        }
    }

    /** Edit pending or confirmed orders and atomically rebalance reservations. */
    public function update(Order $order, array $input, User $actor): Order
    {
        $payload = $this->normalize($input);

        return DB::transaction(function () use ($order, $input, $payload, $actor): Order {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $locked->load(['items', 'payment']);
            $this->assertVersion($locked, $input['version']);

            if (! in_array($locked->status, ['Pending', 'Confirmed'], true) || $locked->payment !== null) {
                $this->invalid('order', 'Only pending or confirmed orders without any payment record can be edited.');
            }

            $changedClient = (int) $locked->client_id !== $payload['client_id'];
            $client = $this->lockClient($payload['client_id'], $changedClient);
            $old = $locked->items->keyBy('flower_id');
            $flowers = $this->lockFlowers(array_unique([...$old->keys()->all(), ...array_keys($payload['items'])]));
            $lines = $this->lines($flowers, $payload['items'], $old);

            $this->assertAvailability($flowers, $payload['items'], $locked->code);
            [$subtotal, $fee, $total] = $this->totals($lines, $payload['method'], $locked->delivery_fee_snapshot_cents);

            if ($changedClient) {
                $locked->client_id = $client->id;
                $locked->client_code = $client->code;
                $locked->client_name = $client->user->name;
                $locked->client_email = $client->user->email;
            }

            $locked->fill([
                'method' => $payload['method'],
                'address' => $payload['address'],
                'notes' => $payload['notes'],
                'subtotal_cents' => $subtotal,
                'fee_cents' => $fee,
                'total_cents' => $total,
            ])->save();

            $this->replaceItems($locked, $lines);

            $this->syncHolds($locked, $flowers, $payload['items']);

            $this->history($locked, $actor, 'Order details updated.');
            $locked->unsetRelations();

            return $locked;
        }, 3);
    }

    /** Coordinate staff transitions and stock reservations. */
    public function action(Order $order, array $input, User $actor): Order
    {
        return DB::transaction(function () use ($order, $input, $actor): Order {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $locked->load(['items', 'payment']);
            $desired = $input['status'];

            if ($desired === 'Confirmed' && $actor->role !== User::ROLE_ADMIN) {
                abort(403, 'Only an administrator can confirm an order.');
            }

            if ($locked->status === $desired) {
                return $locked;
            }

            $this->assertVersion($locked, $input['version']);

            if (in_array($locked->status, ['Completed', 'Cancelled', 'Delivered'], true)) {
                $this->invalid('status', 'This order can no longer be changed from Order Management.');
            }

            $next = $this->nextStatus($locked);

            if ($desired !== 'Cancelled' && $desired !== $next) {
                $this->invalid('status', 'This transition is not available from the current order state.');
            }

            if ($desired === 'Cancelled') {
                $reason = trim($input['reason'] ?? '');

                if ($reason === '') {
                    $this->invalid('reason', 'Explain why this order is cancelled.');
                }

                $this->cancelOrder($locked, $actor, $reason);
                $locked->unsetRelations();

                return $locked;
            }

            if ($desired === 'Confirmed') {
                $flowers = $this->lockFlowers($locked->items->pluck('flower_id')->all());
                $quantities = $locked->items->mapWithKeys(
                    fn (OrderItem $item) => [(int) $item->flower_id => (int) $item->quantity]
                )->all();
                $this->assertAvailability($flowers, $quantities, $locked->code);
                $this->syncHolds($locked, $flowers, $quantities);
            }

            $locked->status = $desired;
            $locked->save();

            $this->history($locked, $actor, 'Order marked '.$desired.'.');

            if ($locked->method === 'Customer Pickup') {
                $this->completePaidOrder($locked, $actor);
            }

            if ($desired === 'Ready for Delivery') {
                app(DeliveryService::class)->createForOrder($locked, $actor);
            }

            $locked->unsetRelations();

            return $locked;
        }, 3);
    }

    /** Close a fully refunded order whose stock is still available for resale. Caller holds the order lock. */
    public function cancelAfterFullRefund(Order $order, User $actor, string $note): void
    {
        if ($order->stocked_out || in_array($order->status, ['Cancelled', 'Completed', 'Delivered', 'Out for Delivery'], true)) {
            return;
        }

        if ($order->method === 'Delivery' && Delivery::query()->where('order_id', $order->id)->whereNotNull('dispatched_at')->exists()) {
            return;
        }

        $this->cancelOrder($order, $actor, $note);
    }

    /** Release unissued stock and append the cancellation to order history. */
    private function cancelOrder(Order $order, User $actor, string $note): void
    {
        $order->loadMissing('items');
        $flowers = $this->lockFlowers($order->items->pluck('flower_id')->all());
        $this->syncHolds($order, $flowers, []);

        $order->status = 'Cancelled';
        $order->save();
        $this->history($order, $actor, $note);
    }

    /** Complete an eligible paid order within the caller's transaction and order lock. */
    public function completePaidOrder(Order $order, User $actor): void
    {
        $pickup = $order->method === 'Customer Pickup' && in_array($order->status, ['Confirmed', 'Processing', 'Ready for Pickup'], true);
        $delivered = $order->method === 'Delivery' && $order->status === 'Delivered' && $order->stocked_out;
        if (! $pickup && ! $delivered) {
            return;
        }

        $order->loadMissing('payment');
        if ($order->payment?->status !== 'Confirmed' || $order->payment->amount_cents !== $order->total_cents) {
            return;
        }

        $completedAt = now();
        if ($pickup) {
            $this->fulfillPaidPickup($order, $actor, $completedAt);
        }

        $order->status = 'Completed';
        $order->completed_at = $completedAt;
        $order->save();
        $this->history($order, $actor, $pickup
            ? 'Full payment confirmed; reserved pickup stock issued and sale recorded.'
            : 'Full payment and delivery confirmed.');
    }

    /** Fulfill all reserved items and record one sale for the paid pickup. */
    private function fulfillPaidPickup(Order $order, User $actor, CarbonInterface $completedAt): void
    {
        $order->loadMissing('items');
        if ($order->stocked_out || $order->items->isEmpty()) {
            $this->invalid('order', 'Only an outstanding pickup with items can be completed.');
        }

        $this->lockFlowers($order->items->pluck('flower_id')->all());
        foreach ($order->items->sortBy('flower_id') as $item) {
            $reservation = InventoryReservation::query()
                ->where('flower_id', $item->flower_id)
                ->where('reference', $order->code)
                ->lockForUpdate()
                ->first();

            if (
                $reservation === null
                || $reservation->status !== 'Active'
                || (int) $reservation->quantity !== (int) $item->quantity
            ) {
                $this->invalid('order', 'The order reservation is missing or inconsistent.');
            }

            app(InventoryService::class)->fulfillOrderReservation(
                $reservation,
                $item->fulfillment_key,
                $actor,
                $order->code
            );
        }

        $order->stocked_out = true;

        $sale = SalesRecord::create([
            'order_id' => $order->id,
            'client_id' => $order->client_id,
            'code' => 'TMP-'.Str::ulid(),
            'client_name' => $order->client_name,
            'client_code' => $order->client_code,
            'items' => $order->items->map(
                fn (OrderItem $item) => $this->itemRow($item)
            )->values()->all(),
            'subtotal_cents' => $order->subtotal_cents,
            'fee_cents' => $order->fee_cents,
            'total_cents' => $order->total_cents,
            'completed_at' => $completedAt,
        ]);

        $sale->code = 'SALE-'.str_pad((string) $sale->id, 3, '0', STR_PAD_LEFT);
        $sale->save();
    }

    /** Expose a credential-free order DTO with immutable item snapshots and exact cents. */
    public function row(Order $order, User $actor): array
    {
        $order->loadMissing(['items.flower:id,image_path', 'histories', 'payment']);
        $payment = $order->payment;
        $paymentLabel = 'Unpaid';
        $paidCents = 0;
        if ($payment?->status === 'Confirmed' || $payment?->status === 'Refunded') {
            $paymentLabel = $payment->status === 'Confirmed' ? 'Paid' : 'Refunded';
            // Keep the recorded payment amount. Refunds have their own entries.
            $paidCents = (int) $payment->amount_cents;
        }

        return [
            'dbId' => (int) $order->id,
            'id' => $order->code,
            'clientDbId' => (int) $order->client_id,
            'clientId' => $order->client_code,
            'clientName' => PresentationClient::displayName($order),
            'date' => $order->created_at->copy()->setTimezone('Asia/Manila')->format('Y-m-d'),
            'method' => $order->method,
            'address' => $order->address ?? '',
            'notes' => $order->notes ?? '',
            'status' => $order->status,
            'payment' => $paymentLabel,
            'paidCents' => $paidCents,
            'subtotalCents' => (int) $order->subtotal_cents,
            'deliveryFeeCents' => (int) $order->fee_cents,
            'deliveryFeeSnapshotCents' => $order->delivery_fee_snapshot_cents,
            'totalCents' => (int) $order->total_cents,
            'stockedOut' => (bool) $order->stocked_out,
            'version' => $this->version($order),
            'items' => $order->items->sortBy('flower_id')->map(
                fn (OrderItem $item) => [
                    ...$this->itemRow($item),
                    'imageUrl' => $item->catalogImageUrl(),
                ]
            )->values()->all(),
            'history' => $order->histories->sortBy('id')->map(
                fn (OrderHistory $entry) => [
                    'status' => $entry->status,
                    'date' => $entry->created_at->copy()->setTimezone('Asia/Manila')->toIso8601String(),
                    'actor' => $entry->actor_name,
                    'note' => $entry->note,
                ]
            )->values()->all(),
            'canConfirm' => $actor->role === User::ROLE_ADMIN && $order->status === 'Pending',
            'editable' => in_array($order->status, ['Pending', 'Confirmed'], true) && $payment === null,
            'nextStatus' => $order->status === 'Pending' && $actor->role !== User::ROLE_ADMIN
                ? null
                : $this->nextStatus($order),
        ];
    }

    /** Read the explicitly configured fee; null means new Delivery orders are unavailable. */
    public function configuredDeliveryFee(): ?int
    {
        return $this->deliveryFees->currentFee();
    }

    /** Normalize duplicate lines before hashing, pricing, and availability checks. */
    private function normalize(array $input): array
    {
        $items = [];

        foreach ($input['items'] as $line) {
            $id = (int) $line['flower_id'];
            $quantity = (int) $line['quantity'];

            if ($quantity < 1 || $quantity > 100000) {
                $this->invalid('items', 'Each requested quantity must be from 1 to 100000.');
            }

            $items[$id] = ($items[$id] ?? 0) + $quantity;

            if ($items[$id] > 100000) {
                $this->invalid('items', 'The combined quantity for each catalog item must not exceed 100000.');
            }
        }

        if (count($input['items']) < 1 || count($input['items']) > 50) {
            $this->invalid('items', 'Provide from one to fifty item rows.');
        }

        ksort($items, SORT_NUMERIC);

        $method = $input['method'];

        if (! in_array($method, ['Customer Pickup', 'Delivery'], true)) {
            $this->invalid('method', 'Select Customer Pickup or Delivery.');
        }

        $address = $method === 'Delivery' ? trim($input['address'] ?? '') : null;

        if ($method === 'Delivery' && $address === '') {
            $this->invalid('address', 'A delivery address is required.');
        }

        $notes = trim($input['notes'] ?? '');

        return [
            'client_id' => (int) $input['client_id'],
            'method' => $method,
            'address' => $address,
            'notes' => $notes === '' ? null : $notes,
            'items' => $items,
        ];
    }

    /** Lock client account first, then its profile, matching Client Management. */
    private function lockClient(int $id, bool $requireActive, bool $validate = true): Client
    {
        $profile = Client::query()->findOrFail($id);
        $user = User::query()->lockForUpdate()->findOrFail($profile->user_id);
        $client = Client::query()->lockForUpdate()->findOrFail($id);

        if ((int) $client->user_id !== (int) $user->id) {
            $this->invalid('client_id', 'The client account association changed. Refresh before retrying.');
        }

        $client->setRelation('user', $user);

        if ($validate) {
            $this->assertClient($client, $requireActive);
        }

        return $client;
    }

    /** Validate a locked account only after checking for a completed creation replay. */
    private function assertClient(Client $client, bool $requireActive): void
    {
        if ($client->user->role !== User::ROLE_CLIENT) {
            $this->invalid('client_id', 'Select a valid client account.');
        }

        if ($requireActive && ! $client->user->is_active) {
            $this->invalid('client_id', 'Only active clients can be selected for a new order.');
        }
    }

    /** Lock the full old/new item union in ascending order before touching stock or holds. */
    private function lockFlowers(array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);

        $rows = Flower::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($rows->count() !== count($ids)) {
            $this->invalid('items', 'A requested catalog item no longer exists.');
        }

        return $rows;
    }

    /** Preserve existing line snapshots; new selections use active Sales-owned current prices. */
    private function lines(Collection $flowers, array $quantities, Collection $old): array
    {
        $prices = FlowerPrice::query()
            ->whereIn('flower_id', array_keys($quantities))
            ->lockForUpdate()
            ->get()
            ->keyBy('flower_id');

        $lines = [];

        foreach ($quantities as $id => $quantity) {
            $flower = $flowers->get($id);
            $previous = $old->get($id);

            if ($flower->status !== 'Active' && ($previous === null || $quantity > $previous->quantity)) {
                $this->invalid('items', 'Inactive items may only retain or reduce an existing line quantity.');
            }

            $price = $previous !== null
                ? (int) $previous->unit_price_cents
                : (int) ($prices->get($id)?->price_cents ?? 0);

            if ($price < 1 || $price > Money::MAX_CENTS || $quantity > intdiv(Money::MAX_CENTS, $price)) {
                $this->invalid('items', 'A valid selling price is required and item totals must fit the supported monetary range.');
            }

            $lines[] = [
                'flower_id' => $id,
                'flower_code' => $previous?->flower_code ?? $flower->code,
                'name' => $previous?->name ?? $flower->name,
                'product_type' => $previous?->product_type ?? $flower->product_type,
                'base_unit' => $previous?->base_unit ?? $flower->product_type,
                'quantity' => $quantity,
                'unit_price_cents' => $price,
                'subtotal_cents' => $price * $quantity,
                'fulfillment_key' => $previous?->fulfillment_key ?? (string) Str::uuid(),
            ];
        }

        return $lines;
    }

    /** Compute bounded integer monetary totals while preserving existing Delivery fee snapshots. */
    private function totals(array $lines, string $method, ?int $deliveryFee): array
    {
        $subtotal = 0;

        foreach ($lines as $line) {
            if ($subtotal > Money::MAX_CENTS - $line['subtotal_cents']) {
                $this->invalid('items', 'The order exceeds the supported monetary range.');
            }

            $subtotal += $line['subtotal_cents'];
        }

        $fee = $method === 'Customer Pickup' ? 0 : $deliveryFee;

        if ($fee === null) {
            $this->invalid('method', 'Delivery orders are unavailable until the delivery fee is configured.');
        }

        if ($subtotal > Money::MAX_CENTS - $fee) {
            $this->invalid('items', 'The order total exceeds the supported monetary range.');
        }

        return [$subtotal, $fee, $subtotal + $fee];
    }

    /** Use current locking reads even when earlier account reads created a repeatable-read snapshot. */
    private function assertAvailability(
        Collection $flowers,
        array $quantities,
        ?string $ownReference = null,
        bool $identifyFlower = false,
    ): void {
        $ids = $flowers->keys()->all();

        $batches = InventoryBatch::query()
            ->whereIn('flower_id', $ids)
            ->where('spoiled', false)
            ->lockForUpdate()
            ->get();

        $holds = InventoryReservation::query()
            ->whereIn('flower_id', $ids)
            ->where('status', 'Active')
            ->lockForUpdate()
            ->get();

        foreach ($quantities as $id => $quantity) {
            $physical = (int) $batches->where('flower_id', $id)->sum('remaining_quantity');

            $reserved = (int) $holds
                ->where('flower_id', $id)
                ->filter(fn ($hold) => $hold->reference !== $ownReference)
                ->sum('quantity');

            if ($quantity > $physical - $reserved) {
                if ($identifyFlower) {
                    $flower = $flowers->get($id);
                    $available = max(0, $physical - $reserved);
                    $this->invalid('items', "$flower->name has ".number_format($available).' '
                        .Str::plural(strtolower($flower->product_type), $available).' available. Update your cart and try again.');
                }

                $this->invalid('items', 'Insufficient stock is available for one or more requested items.');
            }
        }
    }

    /** Replace editable lines while recording deleted item snapshots through the observer. */
    private function replaceItems(Order $order, array $lines): void
    {
        $oldItems = $order->items()
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($oldItems as $oldItem) {
            $oldItem->delete();
        }

        foreach ($lines as $line) {
            $order->items()->create($line);
        }

        $order->unsetRelation('items');
    }

    /** Synchronize one reservation per order and locked flower, using model writes for the audit trail. */
    private function syncHolds(Order $order, Collection $flowers, array $quantities): void
    {
        foreach ($flowers as $flower) {
            $hold = InventoryReservation::query()->lockForUpdate()->firstOrNew([
                'flower_id' => $flower->id,
                'reference' => $order->code,
            ]);

            if (isset($quantities[$flower->id])) {
                $hold->fill(['quantity' => $quantities[$flower->id], 'status' => 'Active'])->save();
            } elseif ($hold->status === 'Active') {
                $hold->status = 'Released';
                $hold->save();
            }
        }
    }

    /** Determine only transitions owned by this module; Delivery completion is intentionally absent. */
    private function nextStatus(Order $order): ?string
    {
        return match ($order->status) {
            'Pending' => 'Confirmed',
            'Confirmed' => 'Processing',
            'Processing' => $order->method === 'Customer Pickup'
                ? 'Ready for Pickup'
                : 'Ready for Delivery',
            default => null,
        };
    }

    /** Fingerprint public business state plus the current payment record, excluding credentials. */
    private function version(Order $order): string
    {
        $order->loadMissing(['items', 'payment']);

        return hash('sha256', json_encode([
            'order' => $order->only([
                'id',
                'code',
                'client_id',
                'client_code',
                'client_name',
                'client_email',
                'method',
                'address',
                'notes',
                'status',
                'subtotal_cents',
                'fee_cents',
                'total_cents',
                'stocked_out',
                'completed_at',
            ]),
            'items' => $order->items->sortBy('flower_id')->map(
                fn ($item) => $item->only([
                    'flower_id',
                    'flower_code',
                    'name',
                    'product_type',
                    'base_unit',
                    'quantity',
                    'unit_price_cents',
                    'subtotal_cents',
                    'fulfillment_key',
                ])
            )->values()->all(),
            'payment' => $order->payment?->only([
                'id',
                'code',
                'amount_cents',
                'status',
                'method',
                'reference',
                'remarks',
                'confirmed_by',
                'confirmed_at',
            ]),
        ], JSON_THROW_ON_ERROR));
    }

    /** Reject an edit/action issued against stale business state. */
    private function assertVersion(Order $order, string $version): void
    {
        if (! hash_equals($this->version($order), strtolower($version))) {
            $this->invalid('version', 'This order changed. Refresh and review its latest state before saving.');
        }
    }

    /** Return the existing request's order only when actor and canonical payload match. */
    private function replay(Order $order, string $hash): Order
    {
        if (! hash_equals($order->request_hash, $hash)) {
            $this->invalid('request_key', 'This creation request key was already used for different order details.');
        }

        return $order;
    }

    /** Expose the immutable commercial item snapshot in exact integer cents. */
    private function itemRow(OrderItem $item): array
    {
        return [
            'flowerDbId' => (int) $item->flower_id,
            'flowerId' => $item->flower_code,
            'flowerName' => $item->name,
            'itemType' => $item->product_type,
            'baseUnit' => $item->base_unit,
            'quantity' => (int) $item->quantity,
            'unitPriceCents' => (int) $item->unit_price_cents,
            'subtotalCents' => (int) $item->subtotal_cents,
        ];
    }

    /** Append workflow history with an actor-name snapshot. */
    private function history(Order $order, User $actor, string $note): void
    {
        OrderHistory::create([
            'order_id' => $order->id,
            'status' => $order->status,
            'note' => Str::limit($note, 1000, ''),
            'actor_id' => $actor->id,
            'actor_name' => Str::limit($actor->name, 255, ''),
        ]);
    }

    /** Surface domain failures using standard JSON validation errors. */
    private function invalid(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
