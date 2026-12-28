<?php

namespace Database\Seeders;

use App\Models\Client;
use App\Models\Delivery;
use App\Models\Flower;
use App\Models\FlowerPrice;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use App\Services\AuditService;
use App\Services\BatchObservationService;
use App\Services\DeliveryService;
use App\Services\InventoryService;
use App\Services\OrderService;
use App\Services\SalesPaymentService;
use App\Support\Money;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Reproducible synthetic data for a fresh local or testing database. */
class FlowerTrack extends Seeder
{
    // Simulated late-age daily rates, not measured shelf lives or assigned risk levels.
    private const LATE_RATES = [
        'Purple Tulip' => 0.012,
        'Orange Tulip' => 0.033,
        'White Tulip' => 0.11,
        'Purple Orchid' => 0.175,
    ];

    private const UNTOUCHED = [201, 202, 203];

    private const MARKER = 'FlowerTrack 195 Seeded';

    private User $admin;

    private User $supplier;

    private User $driver;

    /** @var list<Client> */
    private array $clients = [];

    /** @var array<int, Flower> */
    private array $flowers = [];

    /** Build the presentation database once. A repeat run restores missing photos only. */
    public function run(): void
    {
        $this->guardEnvironment();
        if (DB::table('audit_events')->where('source', 'PresentationSeed')->where('action', self::MARKER)->exists()) {
            $this->restoreImages();
            $this->call(PresentationAccountSeeder::class);
            $this->command?->info('Existing presentation batches kept. Missing images restored. Rebuilding the status showcase requires a fresh demo database.');

            return;
        }
        foreach (['users', 'flowers', 'clients', 'inventory_batches', 'orders', 'batch_daily_observations', 'audit_events'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Presentation seeding requires a freshly migrated database.');
            }
        }
        $this->restoreImages();
        $oldCarbon = Carbon::getTestNow();
        $oldImmutable = CarbonImmutable::getTestNow();
        $oldUser = Auth::user();
        try {
            DB::transaction(function (): void {
                $this->accounts();
                Auth::setUser($this->admin);
                Model::withoutEvents(function (): void {
                    $this->catalog();
                    DB::table('delivery_fee_settings')->where('id', 1)->update(['fee_cents' => 10000]);
                });
                $this->history();
                // Record actual demo transactions in the audit trail, not the bulk history import.
                $this->operations();
                Model::withoutEvents(function (): void {
                    $this->drafts();
                    app(AuditService::class)->record(
                        module: 'Inventory Management', action: 'Stock-out rejected', record: $this->flowers[211],
                        result: 'Failed', description: 'Simulated attempt to issue a depleted bouquet. No stock changed.',
                        actor: $this->supplier, source: 'PresentationSeed',
                    );
                    app(AuditService::class)->record(
                        module: 'Presentation Setup', action: self::MARKER,
                        description: 'Monthly inventory history loaded from January 2026.',
                        actor: $this->admin, source: 'PresentationSeed',
                    );
                });
            });
        } finally {
            Carbon::setTestNow($oldCarbon);
            CarbonImmutable::setTestNow($oldImmutable);
            if ($oldUser !== null) {
                Auth::setUser($oldUser);
            } else {
                Auth::forgetUser();
            }
        }
        $this->call(PresentationAccountSeeder::class);
        $this->command?->info('Synthetic presentation data seeded. Demo login password: 123. Run php artisan spoilage:train then php artisan db:seed --class=FlowerTrackForecastSeeder for forecasts.');
    }

    private function guardEnvironment(): void
    {
        $database = DB::connection()->getDatabaseName();
        $isolatedTest = app()->environment('testing') && $database === ':memory:';
        if (! app()->environment('local', 'testing') || ($database !== 'flowertrack_ims' && ! $isolatedTest)) {
            throw new RuntimeException('Presentation seeding requires flowertrack_ims in a local or testing environment, or an in-memory test database.');
        }
    }

    // Keep service timestamps and audit events on the same simulated business date.
    private function setClock(CarbonImmutable $time): void
    {
        Carbon::setTestNow($time->utc());
        CarbonImmutable::setTestNow($time->utc());
    }

    private function accounts(): void
    {
        $today = CarbonImmutable::now('Asia/Manila');
        $start = CarbonImmutable::parse('2026-01-01', 'Asia/Manila');
        $joined = 0;
        foreach (['admin' => User::ROLE_ADMIN, 'supplier' => User::ROLE_SUPPLIER, 'driver' => User::ROLE_DELIVERY] as $login => $role) {
            $this->setClock($start->subDays(14 - $joined++));
            $this->{$login} = User::forceCreate([
                'name' => config("presentation.$login.name"), 'email' => config("presentation.$login.email"),
                'password' => '123', 'role' => $role, 'is_active' => true,
                'must_change_password' => false, 'email_verified_at' => now(),
            ]);
        }
        for ($index = 0; $index < 6; $index++) {
            $this->setClock($start->subDays(10 - $index));
            $profile = config('presentation.client'.($index + 1));
            $user = User::forceCreate([
                'name' => $profile['name'], 'email' => $profile['email'],
                'password' => '123', 'role' => User::ROLE_CLIENT, 'is_active' => $index !== 5,
                'must_change_password' => false, 'email_verified_at' => now(),
            ]);
            $this->clients[] = Client::create([
                'code' => 'CLI-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'user_id' => $user->id, 'phone' => '0900000000'.($index + 1),
                'address' => $profile['address'],
            ]);
        }
        $this->setClock($today);
    }

    /** Copy missing photos only after verifying their contents. */
    private function restoreImages(): void
    {
        $disk = Storage::disk('public');
        $rows = json_decode(file_get_contents(database_path('data/ft195.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($rows as $row) {
            $path = $row['image'];
            if ($path === null || $disk->exists($path)) {
                continue;
            }
            $source = database_path('data/ft195/'.basename($path));
            if (! is_file($source) || hash_file('sha256', $source) !== $row['sha256']
                || ! $disk->put($path, file_get_contents($source))) {
                throw new RuntimeException("Could not install catalog photo: $path");
            }
        }
    }

    /** Link each bouquet to the primary stem used by the forecast. */
    private function catalog(): void
    {
        $rows = json_decode(file_get_contents(database_path('data/ft195.json')), true, flags: JSON_THROW_ON_ERROR);
        $stems = [];
        $images = [];
        foreach ($rows as $index => $row) {
            $path = $row['image'];
            $isStem = $path === null;
            if (! $isStem) {
                $file = Storage::disk('public')->path($path);
                if (! $row['stems'] || ! is_file($file) || hash_file('sha256', $file) !== $row['sha256']) {
                    throw new RuntimeException("Check stem references and image: $path");
                }
                $images[$row['sha256']] = true;
            }
            $flower = Flower::create([
                'code' => 'FLW-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'product_type' => $isStem ? 'Stem' : 'Bouquet',
                // Forecasting supports one primary variety. Keep all display links below.
                'component_stem_flower_id' => $isStem ? null : ($stems[$row['stems'][0]] ?? throw new RuntimeException('Missing primary stem')),
                'name' => $row['name'], 'category' => $row['category'],
                'minimum_stock' => $isStem ? 30 + $index % 6 * 10 : 4 + $index % 9, 'image_path' => $path,
                'description' => $isStem ? $row['name'].' sold per stem.' : 'Featured flowers: '.implode(', ', $row['stems']).'.',
                'status' => 'Active',
            ]);
            $this->flowers[$index + 1] = $flower;
            FlowerPrice::create(['flower_id' => $flower->id, 'price_cents' => $row['price']]);
            if ($isStem) {
                $stems[$row['name']] = $flower->id;
                DB::table('inventory_unit_settings')->insert(['flower_id' => $flower->id, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                foreach ($row['stems'] as $stem) {
                    DB::table('bouquet_stems')->insert(['bouquet_id' => $flower->id,
                        'stem_id' => $stems[$stem] ?? throw new RuntimeException("Unknown stem: $stem")]);
                }
            }
        }
        if (count($images) !== 195 || count($rows) !== 220 || count($stems) !== 25) {
            throw new RuntimeException('Incomplete FlowerTrack catalog.');
        }
    }

    /** Reconcile today’s observations after orders and inventory deductions. */
    private function drafts(): void
    {
        $service = app(BatchObservationService::class);
        $ids = DB::table('inventory_batches')
            ->where('received_date', '>=', CarbonImmutable::now('Asia/Manila')->startOfMonth()->toDateString())
            ->pluck('id');
        foreach ($ids as $id) {
            $movement = InventoryMovement::where('batch_id', $id)->latest('created_at')->latest('id')->firstOrFail();
            if ($movement->created_at->setTimezone('Asia/Manila')->isSameDay(CarbonImmutable::now('Asia/Manila'))) {
                $service->refreshDraft($movement);
            }
        }
        $today = CarbonImmutable::now('Asia/Manila')->toDateString();
        $valid = DB::table('batch_daily_observations as d')->join('inventory_batches as b', 'd.batch_id', '=', 'b.id')
            ->whereDate('d.observation_date', $today)->where('d.is_complete', false)
            ->whereColumn('d.closing_quantity', 'b.remaining_quantity')->count();
        if ($valid !== count($this->flowers)) {
            throw new RuntimeException('Daily drafts do not reconcile. Check the Manila business date.');
        }
    }

    /** Generate one receipt per product per month, using Manila dates. */
    private function history(): void
    {
        $today = CarbonImmutable::now('Asia/Manila');
        $start = CarbonImmutable::parse('2026-01-01', 'Asia/Manila');
        if ($today->lt($start)) {
            throw new RuntimeException('The monthly presentation starts in January 2026.');
        }

        for ($month = $start; $month->lte($today); $month = $month->addMonth()) {
            $received = $month->setTime(8, 0)->min($today)->utc();
            Carbon::setTestNow($received);
            CarbonImmutable::setTestNow($received);
            // Rotate three pickup products per completed month. Current orders run below.
            $first = 26 + ($month->month - 1) * 12;
            $pickups = $month->isSameMonth($today) ? [] : [$first => 4, $first + 4 => 11, $first + 8 => 18];
            foreach ($this->flowers as $key => $flower) {
                if (isset($pickups[$key])) {
                    $this->monthlyBatch($flower, $key, $month, $today, $pickups[$key]);
                    $this->setClock($received);
                } else {
                    Model::withoutEvents(fn () => $this->monthlyBatch($flower, $key, $month, $today));
                }
            }
        }
        Carbon::setTestNow($today->utc());
        CarbonImmutable::setTestNow($today->utc());
    }

    /** Simulate daily releases and losses without adding a new receipt each day. */
    private function monthlyBatch(Flower $flower, int $key, CarbonImmutable $month, CarbonImmutable $today, ?int $pickupDay = null): void
    {
        $stem = $flower->product_type === Flower::TYPE_STEM;
        $count = $stem ? null : [6, 9, 12, 18][$key % 4];
        $variety = $stem ? $flower->name : $flower->componentStem->name;
        // Use the same age pattern for a stem and its linked bouquets.
        $peak = self::LATE_RATES[$variety] ?? (10 + hexdec(substr(sha1($variety), 0, 2)) % 26) / 1000;
        $variation = ($key * 37 + $month->month * 13) % 101;
        $initial = $stem ? 720 + $variation * 4 : 85 + $variation;
        $storage = $key % 3 === 0 ? 'Ambient' : 'Chilled';
        $untouched = $month->isSameMonth($today) && in_array($key, self::UNTOUCHED, true);
        $receipt = app(InventoryService::class)->stockIn([
            'request_key' => (string) Str::uuid(), 'flower_id' => $flower->id,
            'quantity' => $initial, 'stems_per_bouquet' => $count,
            'unit' => $flower->product_type, 'received' => $month->toDateString(),
            'storage_condition' => $storage, 'remarks' => 'Supplier delivery checked and received.',
        ], $this->supplier);
        $batchId = $receipt['batch_id'];
        if ($month->isSameDay($today)) {
            return;
        }

        $end = $month->endOfMonth()->min($today);
        $operationId = $untouched ? null : DB::table('inventory_operations')->insertGetId([
            'request_key' => (string) Str::uuid(), 'payload_hash' => hash('sha256', "monthly/$batchId"),
            'flower_id' => $flower->id, 'kind' => 'SyntheticHistoryImport',
            'actor_id' => $this->admin->id, 'actor_name' => $this->admin->name,
            'result' => json_encode(['batch_id' => $batchId], JSON_THROW_ON_ERROR),
            'created_at' => $month->setTime(8, 0)->utc(), 'updated_at' => $end->utc(),
        ]);
        $movements = $observations = [];
        $balance = $initial;
        for ($day = $month; $day->lte($end); $day = $day->addDay()) {
            $date = $day->toDateString();
            $bytes = hash('sha256', "ft195/$key/$date", true);
            $at = $day->setTime(18, 0)->min($today)->utc()->toDateTimeString();
            $opening = $balance;
            if ($day->day === $pickupDay) {
                // Post earlier losses before checkout. The payment service issues the sale stock once.
                DB::table('inventory_movements')->insert($movements);
                $movements = [];
                DB::table('inventory_batches')->where('id', $batchId)->update(['remaining_quantity' => $balance]);
                $this->setClock($day->setTime(10 + $key % 6, $key % 60));
                $sold = min(1 + $key % 5, $balance - 1);
                $this->paidPickup($flower, $sold, $key % 5);
                $balance -= $sold;
            }
            // Monthly deliveries arrive on day one, so receipt day has age zero.
            $age = $day->day - 1;
            $factor = match (true) {
                $age <= 2 => 0.005,
                $age <= 5 => 0.015,
                $age <= 7 => 0.03,
                $age <= 10 => 0.35,
                $age <= 14 => 0.65,
                default => 1.0,
            };
            $dailyRate = $peak * $factor * (0.95 + ord($bytes[0]) / 2550);
            $spoiled = min($balance - 1, (int) round($balance * $dailyRate));
            $released = (int) floor(($balance - $spoiled) * 0.01);
            if ($day->isSameDay($today) && $spoiled + $released === 0 && $opening > 1) {
                $released = 1;
            }
            if ($untouched) {
                $spoiled = $released = 0;
            }
            // Clear the remaining stock only at the end of a completed month.
            if ($day->isLastOfMonth() && ! $day->isSameDay($today)) {
                $released = $balance - $spoiled;
            }
            $balance -= $spoiled + $released;
            foreach (['Spoilage' => $spoiled, 'Other use' => $released] as $reason => $quantity) {
                if ($quantity === 0) {
                    continue;
                }
                $movements[] = [
                    'operation_id' => $operationId, 'batch_id' => $batchId, 'flower_id' => $flower->id,
                    'type' => 'Stock-Out', 'quantity' => -$quantity, 'remarks' => $reason === 'Spoilage'
                        ? ['Wilted petals removed during inspection', 'Removed flowers with browning edges', 'Discarded damaged blooms'][$day->day % 3]
                        : ($day->isLastOfMonth() ? 'Remaining stock donated to community center'
                            : ['Window display arrangement', 'In-store floral workshop', 'Counter display refresh'][($key + $day->day) % 3]),
                    'metadata' => json_encode(['reason' => $reason, 'synthetic' => true], JSON_THROW_ON_ERROR),
                    'created_at' => $at, 'updated_at' => $at,
                ];
            }
            if ($day->isSameDay($today) && $spoiled + $released > 0) {
                break; // The ledger service builds today's draft after order fulfillment.
            }
            if ($pickupDay !== null) {
                continue; // Rebuild these days from the combined sales and inventory ledger.
            }
            $observations[] = [
                'batch_id' => $batchId, 'flower_id' => $flower->id, 'observation_date' => $date,
                'received_date' => $month->toDateString(), 'storage_condition' => $storage, 'base_unit' => $flower->product_type,
                'stems_per_bouquet' => $count,
                'stem_equivalent_opening_quantity' => $opening * ($count ?? 1),
                'stem_equivalent_spoiled_quantity' => $spoiled * ($count ?? 1),
                'opening_quantity' => $opening, 'spoiled_quantity' => $spoiled,
                'released_quantity' => $released, 'closing_quantity' => $balance,
                'is_complete' => ! $day->isSameDay($today), 'exclusion_reason' => null, 'source' => BatchObservationService::SOURCE,
                'collected_by' => $day->isSameDay($today) ? null : $this->admin->id, 'verified_at' => $day->isSameDay($today) ? null : $at,
                'created_at' => $at, 'updated_at' => $at,
            ];
        }
        DB::table('inventory_movements')->insert($movements);

        DB::table('inventory_batches')->where('id', $batchId)->update(['remaining_quantity' => $balance, 'updated_at' => $at]);
        if ($pickupDay === null) {
            DB::table('batch_daily_observations')->insert($observations);
        } else {
            $this->setClock($end->addSecond());
            app(BatchObservationService::class)->collect($month->toDateString(), $end->toDateString(),
                $batchId, $this->admin);
        }
    }

    private function paidPickup(Flower $flower, int $quantity, int $client): void
    {
        Auth::setUser($this->supplier);
        $order = app(OrderService::class)->store([
            'request_key' => (string) Str::uuid(), 'client_id' => $this->clients[$client]->id,
            'method' => 'Customer Pickup', 'address' => null, 'notes' => 'Wrap for collection at the counter.',
            'items' => [['flower_id' => $flower->id, 'quantity' => $quantity]],
        ], $this->supplier);
        Auth::setUser($this->admin);
        foreach (['Confirmed', 'Processing', 'Ready for Pickup'] as $status) {
            $this->transition($order, $status);
        }
        $this->payment($order, true);
    }

    /** Create demo balances and walk orders through the normal services. */
    private function operations(): void
    {
        Auth::setUser($this->supplier);
        // Close selected receipts by their actual reason and leave others below minimum.
        foreach ([207 => 1, 208 => 2, 209 => 3, 211 => 0, 212 => 0, 213 => 0, 214 => 0, 215 => 0, 216 => 0, 217 => 0] as $key => $target) {
            $flower = $this->flowers[$key];
            $batch = DB::table('inventory_batches')->where('flower_id', $flower->id)->latest('id')->first();
            $spoiled = in_array($key, [213, 214, 215], true);
            app(InventoryService::class)->stockOut([
                'request_key' => (string) Str::uuid(), 'flower_id' => $flower->id,
                'batch_id' => $batch->id, 'quantity' => $batch->remaining_quantity - $target,
                'reason' => $spoiled ? 'Spoilage' : 'Other use',
                'remarks' => $spoiled ? 'Wilted petals found during inspection' : 'Allocated to event arrangements',
            ], $this->supplier);
            if ($key >= 216) {
                $flower->forceFill(['status' => 'Inactive'])->save();
            }
        }
        // Keep the same order numbers and item combinations on every presentation reset.
        $pickups = [
            'Partial refund', 'Full refund', 'Completed', 'Completed', 'Completed', 'Completed', 'Completed',
            'Payment pending', 'Pending', 'Confirmed', 'Processing', 'Cancelled',
        ];
        $deliveries = [
            'Pending', 'Assigned', 'Out for Delivery', 'Scheduled', 'Rescheduled', 'Cancelled', 'Failed', 'Delivered', 'Delivered', 'Delivered',
        ];
        // Sales use this month's live receipts. Keep open deliveries recent.
        $today = CarbonImmutable::now('Asia/Manila');
        $receipt = $today->startOfMonth()->setTime(8, 0);
        $daysAgo = [25, 21, 16, 12, 8, 5, 2, 1, 0, 1, 2, 9, 0, 0, 0, 0, 0, 6, 3, 0, 2, 1];
        foreach (array_merge($pickups, $deliveries) as $index => $scenario) {
            $when = $today->subDays($daysAgo[$index])->setTime(9 + $index % 8, $index * 2);
            $this->setClock($when->max($receipt)->min($today));
            $isDelivery = $index >= count($pickups);
            $order = $this->createOrder($index, $isDelivery);
            if ($scenario === 'Pending' && ! $isDelivery) {
                continue;
            }
            $this->transition($order, 'Confirmed');
            if ($scenario === 'Confirmed') {
                continue;
            }
            if ($scenario === 'Cancelled' && ! $isDelivery) {
                $this->transition($order, 'Cancelled', ['reason' => 'Customer cancellation before fulfillment.']);

                continue;
            }
            $this->transition($order, 'Processing');
            if ($scenario === 'Processing') {
                continue;
            }
            $this->transition($order, $isDelivery ? 'Ready for Delivery' : 'Ready for Pickup');
            if (in_array($scenario, ['Completed', 'Partial refund', 'Full refund'], true)) {
                $this->payment($order, true);
                if ($scenario !== 'Completed') {
                    $finance = app(SalesPaymentService::class);
                    $payment = OrderPayment::where('order_id', $order->id)->firstOrFail();
                    $dto = collect($finance->data($this->admin)['payments'])->firstWhere('dbId', $payment->id);
                    $finance->refund($payment, [
                        'request_key' => (string) Str::uuid(), 'version' => $dto['version'],
                        'amount' => $scenario === 'Partial refund' ? '50.00' : Money::format((int) $order->total_cents), 'reason' => 'Refund requested by customer.',
                    ], $this->admin);
                }
            } elseif ($scenario === 'Payment pending') {
                $this->payment($order, false);
            } elseif ($isDelivery && $scenario !== 'Pending') {
                $delivery = Delivery::where('order_id', $order->id)->firstOrFail();
                $this->deliveryScenario($delivery, $index, $order, $scenario);
            }
        }
        $this->setClock($today);

        // Earlier sales change the closing stock carried into later days.
        $affected = DB::table('batch_daily_observations')->where('is_complete', false)
            ->whereDate('observation_date', '<', $today->toDateString())
            ->distinct()->pluck('batch_id');
        foreach ($affected as $id) {
            app(BatchObservationService::class)->collect($receipt->toDateString(),
                $today->subDay()->toDateString(), $id, $this->admin);
        }
    }

    private function createOrder(int $index, bool $isDelivery): Order
    {
        $method = $isDelivery ? 'Delivery' : 'Customer Pickup';
        Auth::setUser($this->supplier);
        $order = app(OrderService::class)->store([
            'request_key' => (string) Str::uuid(), 'client_id' => $this->clients[$index % 5]->id,
            'method' => $method, 'address' => $method === 'Delivery' ? $this->clients[$index % 5]->address : null,
            'notes' => $isDelivery ? 'Call recipient before arrival.' : 'Collect at the shop counter.',
            'items' => [['flower_id' => $this->flowers[1 + $index % 4]->id, 'quantity' => 2 + $index % 11],
                ['flower_id' => $this->flowers[26 + $index]->id, 'quantity' => 1 + $index % 4]],
        ], $this->supplier);
        Auth::setUser($this->admin);

        return $order;
    }

    // Add only missing digital collections to an older presentation database.
    protected function addDeliveryPayments(): array
    {
        $this->guardEnvironment();
        return DB::transaction(function (): array {
            $marker = DB::table('audit_events')->where('source', 'PresentationSeed')
                ->where('action', self::MARKER)->lockForUpdate()->first();
            if (! $marker) {
                throw new RuntimeException('This requires an existing FlowerTrack presentation database.');
            }

            $results = [];
            foreach ([20 => 'GC-240021', 21 => 'BT-240022'] as $index => $reference) {
                $existing = OrderPayment::where('reference', $reference)->first();
                if ($existing) {
                    $results[] = $existing->order->code." already exists ($reference)";
                    continue;
                }
                foreach (['admin', 'supplier', 'driver'] as $login) {
                    $this->{$login} = User::where('email', config("presentation.$login.email"))->firstOrFail();
                }
                $this->clients[$index % 5] = Client::where('code', $index === 20 ? 'CLI-001' : 'CLI-002')->firstOrFail();
                foreach ([1 + $index % 4, 26 + $index] as $key) {
                    $this->flowers[$key] = Flower::where('code', sprintf('FLW-%03d', $key))->firstOrFail();
                }

                $order = $this->createOrder($index, true);
                foreach (['Confirmed', 'Processing', 'Ready for Delivery'] as $status) {
                    $this->transition($order, $status);
                }
                $delivery = Delivery::where('order_id', $order->id)->firstOrFail();
                $this->deliveryScenario($delivery, $index, $order, 'Delivered');
                $results[] = $order->code." added ($reference)";
            }

            return $results;
        });
    }

    /** Stop at the requested delivery status so it remains visible in the demo. */
    private function deliveryScenario(Delivery $delivery, int $index, Order $order, string $scenario): void
    {
        if ($scenario === 'Cancelled') {
            $this->deliveryAction($delivery, 'cancel', ['reason' => 'Customer requested a different delivery arrangement.']);

            return;
        }
        $this->deliveryAction($delivery, 'schedule', [
            'scheduled_at' => CarbonImmutable::now('Asia/Manila')->addHours($index - 12)->toIso8601String(),
            'reason' => 'Delivery route scheduled.',
        ]);
        if ($scenario === 'Scheduled') {
            return;
        }
        if ($scenario === 'Rescheduled') {
            $this->deliveryAction($delivery, 'schedule', [
                'scheduled_at' => CarbonImmutable::now('Asia/Manila')->addDay()->toIso8601String(),
                'reason' => 'Recipient requested tomorrow instead.',
            ]);

            return;
        }
        $this->deliveryAction($delivery, 'assign', ['assigned_to' => $this->driver->id, 'reason' => 'Driver assigned for delivery.']);
        if ($scenario === 'Assigned') {
            return;
        }
        $this->deliveryAction($delivery, 'dispatch');
        if ($scenario === 'Failed') {
            $this->deliveryAction($delivery, 'fail', ['reason' => 'Recipient unavailable at the delivery address.']);
        }
        if ($scenario === 'Delivered') {
            $image = database_path('data/ft195/'.basename($this->flowers[26 + $index]->image_path));
            $this->deliveryAction($delivery, 'deliver', [
                'recipient_name' => $order->client_name, 'reason' => 'Recipient accepted the delivery.',
                'proof' => new UploadedFile($image, basename($image), null, null, true),
            ]);
            // Keep rider collections pending so staff can review both photos.
            $collection = [
                'payment_method' => 'Cash', 'payment_amount' => Money::format((int) $order->total_cents),
                'reason' => 'Cash collected on delivery, awaiting verification.',
            ];
            if ($index === 20 || $index === 21) {
                [$method, $reference, $filename, $amount] = $index === 20
                    ? ['GCash', 'GC-240021', 'gcash.png', 138500]
                    : ['Bank Transfer', 'BT-240022', 'bank.png', 258000];
                if ($amount !== $order->total_cents) {
                    throw new RuntimeException("Update the $method receipt to match the order total.");
                }
                $collection = [
                    'payment_method' => $method, 'payment_amount' => Money::format($amount),
                    'payment_reference' => $reference, 'reason' => 'Payment photo submitted for verification.',
                    'proof' => new UploadedFile(database_path('data/payment-proofs/'.$filename), $filename, null, null, true),
                ];
            }
            $this->deliveryAction($delivery, 'payment', $collection);
        }
    }

    /** @param array<string, mixed> $extra */
    private function transition(Order $order, string $status, array $extra = []): void
    {
        $order = $order->fresh();
        app(OrderService::class)->action($order, [
            'status' => $status, 'version' => app(OrderService::class)->row($order, $this->admin)['version'], ...$extra,
        ], $this->admin);
    }

    /** Record the full amount and optionally confirm the payment. */
    private function payment(Order $order, bool $confirm): void
    {
        $finance = app(SalesPaymentService::class);
        $order = $order->fresh();
        $dto = collect($finance->data($this->admin)['orders'])->firstWhere('dbId', $order->id);
        $method = SalesPaymentService::METHODS[($order->id - 1) % 3];
        $finance->recordPayment([
            'request_key' => (string) Str::uuid(), 'version' => $dto['version'], 'order_id' => $order->id,
            'method' => $method, 'reference' => $method === 'Cash' ? null : 'REF-'.$order->code, 'amount' => Money::format((int) $order->total_cents),
            'remarks' => 'Payment for '.$order->code.'.',
        ], $this->admin, true);
        if ($confirm) {
            $payment = OrderPayment::where('order_id', $order->id)->firstOrFail();
            $dto = collect($finance->data($this->admin)['payments'])->firstWhere('dbId', $payment->id);
            $finance->confirm($payment, [
                'request_key' => (string) Str::uuid(), 'version' => $dto['version'],
                'reason' => 'Receipt matched to order total.',
            ], $this->admin);
        }
    }

    /** @param array<string, mixed> $extra */
    private function deliveryAction(Delivery $delivery, string $action, array $extra = []): void
    {
        $delivery = $delivery->fresh();
        $actor = in_array($action, ['dispatch', 'fail', 'deliver', 'payment'], true) ? $this->driver : $this->admin;
        Auth::setUser($actor);
        app(DeliveryService::class)->action($delivery, [
            'action' => $action, 'request_key' => (string) Str::uuid(),
            'version' => app(DeliveryService::class)->row($delivery, $actor)['version'], ...$extra,
        ], $actor);
        Auth::setUser($this->admin);
    }
}
