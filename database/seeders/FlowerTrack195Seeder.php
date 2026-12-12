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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/** Reproducible synthetic data for a fresh local or testing database. */
class FlowerTrack195Seeder extends Seeder
{
    private const STEM_COUNT = 12;

    private const MARKER = 'FlowerTrack 195 Seeded';

    private User $admin;

    private User $supplier;

    private User $driver;

    /** @var list<Client> */
    private array $clients = [];

    /** @var array<int, Flower> */
    private array $flowers = [];

    public function run(): void
    {
        $this->guardEnvironment();
        if (DB::table('audit_events')->where('source', 'PresentationSeed')->where('action', self::MARKER)->exists()) {
            $this->restoreImages();
            $this->command?->info('Presentation data already seeded. Missing images restored.');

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
                Model::withoutEvents(function (): void {
                    $this->accounts();
                    Auth::setUser($this->admin);
                    $this->catalog();
                    $this->history();
                    DB::table('delivery_fee_settings')->where('id', 1)->update(['fee_cents' => 10000]);
                    $this->operations();
                    $this->drafts();
                    app(AuditService::class)->record(
                        module: 'Presentation Setup', action: self::MARKER,
                        description: 'Synthetic revised-dataset presentation import completed; no actual business activity is represented.',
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
        $this->command?->info('Synthetic presentation data seeded. Demo login password: 123. Run php artisan spoilage:train to train the models.');
    }

    private function guardEnvironment(): void
    {
        $database = DB::connection()->getDatabaseName();
        $isolatedTest = app()->environment('testing') && $database === ':memory:';
        if (! app()->environment('local', 'testing') || ($database !== 'flowertrack_ims' && ! $isolatedTest)) {
            throw new RuntimeException('Presentation seeding requires flowertrack_ims in a local or testing environment, or an in-memory test database.');
        }
    }

    private function accounts(): void
    {
        foreach (['admin' => User::ROLE_ADMIN, 'supplier' => User::ROLE_SUPPLIER, 'driver' => User::ROLE_DELIVERY] as $login => $role) {
            $this->{$login} = User::forceCreate([
                'name' => 'Demo '.ucfirst($login), 'email' => $login.'@demo.example.test',
                'password' => '123', 'role' => $role, 'is_active' => true,
                'must_change_password' => false, 'email_verified_at' => now(),
            ]);
        }
        foreach (['Ana Flores', 'Ben Mercado', 'Clara Reyes', 'Diego Cruz'] as $index => $name) {
            $user = User::forceCreate([
                'name' => 'Demo '.$name, 'email' => 'client'.($index + 1).'@demo.example.test',
                'password' => '123', 'role' => User::ROLE_CLIENT, 'is_active' => true,
                'must_change_password' => false, 'email_verified_at' => now(),
            ]);
            $this->clients[] = Client::create([
                'code' => 'CLI-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'user_id' => $user->id, 'phone' => '0900000000'.($index + 1),
                'address' => 'Synthetic presentation address '.($index + 1).', Philippines',
            ]);
        }
    }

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
                'minimum_stock' => $isStem ? 40 : 5, 'image_path' => $path,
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

    private function series($file): iterable
    {
        while (($row = fgetcsv($file, escape: '')) !== false) {
            yield $row;
        }
        // The original four products retain their CSV series. Extend coverage for the rest.
        $end = CarbonImmutable::parse('2026-11-27', 'Asia/Manila');
        foreach ($this->flowers as $key => $flower) {
            if ($key <= 4) {
                continue;
            }
            for ($offset = 89; $offset >= 0; $offset--) {
                $bytes = hash('sha256', "ft195/$key/$offset", true);
                $opening = $flower->product_type === 'Stem' ? 120 + ord($bytes[0]) : 12 + ord($bytes[0]) % 35;
                $spoiled = (int) round($opening * (ord($bytes[1]) % 7) / 100);
                yield [$key, $end->subDays($offset)->toDateString(), $opening, $spoiled];
            }
        }
    }

    private function drafts(): void
    {
        $service = app(BatchObservationService::class);
        $ids = DB::table('inventory_batches')->where('remaining_quantity', '>', 0)->pluck('id');
        foreach ($ids as $id) {
            $service->refreshDraft(InventoryMovement::where('batch_id', $id)->latest('id')->firstOrFail());
        }
        $today = CarbonImmutable::now('Asia/Manila')->toDateString();
        $valid = DB::table('batch_daily_observations as d')->join('inventory_batches as b', 'd.batch_id', '=', 'b.id')
            ->whereDate('d.observation_date', $today)->where('d.is_complete', false)
            ->whereColumn('d.closing_quantity', 'b.remaining_quantity')->count();
        if ($valid !== count($this->flowers)) {
            throw new RuntimeException('Daily drafts do not reconcile. Check the Manila business date.');
        }
    }

    /** Import explicit synthetic history with receipts, spoilage and releases reconciling to each closed batch. */
    private function history(): void
    {
        $file = fopen(database_path('data/flowertrack_demo_history.csv'), 'r');
        if ($file === false) {
            throw new RuntimeException('The presentation forecasting CSV is missing.');
        }
        try {
            if (fgetcsv($file, escape: '') !== ['flower_id', 'observation_date', 'opening_quantity', 'spoiled_quantity']) {
                throw new RuntimeException('Unexpected presentation CSV columns.');
            }
            $shift = CarbonImmutable::parse('2026-11-27', 'Asia/Manila')->diffInDays(CarbonImmutable::now('Asia/Manila')->subDay()->startOfDay(), false);
            $observations = [];
            foreach ($this->series($file) as $row) {
                [$flowerKey, $date, $opening, $spoiled] = $row;
                $flower = $this->flowers[(int) $flowerKey] ?? throw new RuntimeException('Unknown CSV flower.');
                $count = $flower->product_type === 'Bouquet' ? self::STEM_COUNT : null;
                $opening = (int) $opening;
                $spoiled = (int) $spoiled;
                if ($opening <= 0 || $spoiled < 0 || $spoiled > $opening) {
                    throw new RuntimeException('Invalid synthetic history quantities.');
                }
                $day = CarbonImmutable::parse($date, 'Asia/Manila')->addDays((int) $shift);
                $receivedAt = $day->setTime(8, 0)->utc()->format('Y-m-d H:i:s');
                $closedAt = $day->setTime(18, 0)->utc()->format('Y-m-d H:i:s');
                $batchId = DB::table('inventory_batches')->insertGetId([
                    'flower_id' => $flower->id, 'code' => 'HIS-'.$flowerKey.'-'.$day->format('Ymd'),
                    'received_date' => $day->toDateString(), 'received_quantity' => $opening,
                    'receiving_unit' => $flower->product_type, 'stems_per_bouquet' => $count, 'conversion_factor' => 1, 'initial_quantity' => $opening,
                    'remaining_quantity' => 0, 'spoiled' => false, 'storage_condition' => 'Chilled',
                    'remarks' => 'Synthetic dataset import; same-day wholesale releases close this historical cohort.',
                    'created_at' => $receivedAt, 'updated_at' => $closedAt,
                ]);
                $operationId = DB::table('inventory_operations')->insertGetId([
                    'request_key' => (string) Str::uuid(), 'payload_hash' => hash('sha256', implode('|', $row)),
                    'flower_id' => $flower->id, 'kind' => 'SyntheticHistoryImport',
                    'actor_id' => $this->admin->id, 'actor_name' => $this->admin->name,
                    'result' => json_encode(['batch_id' => $batchId], JSON_THROW_ON_ERROR),
                    'created_at' => $receivedAt, 'updated_at' => $closedAt,
                ]);
                $movements = [['Stock-In', $opening, null, $receivedAt]];
                if ($spoiled > 0) {
                    $movements[] = ['Stock-Out', -$spoiled, 'Spoilage', $closedAt];
                }
                if ($opening > $spoiled) {
                    $movements[] = ['Stock-Out', -($opening - $spoiled), 'Other use', $closedAt];
                }
                foreach ($movements as [$type, $quantity, $reason, $at]) {
                    DB::table('inventory_movements')->insert([
                        'operation_id' => $operationId, 'batch_id' => $batchId, 'flower_id' => $flower->id,
                        'type' => $type, 'quantity' => $quantity, 'remarks' => 'Synthetic historical import; '.($reason ?? 'receipt'),
                        'metadata' => json_encode(['reason' => $reason, 'synthetic' => true], JSON_THROW_ON_ERROR),
                        'created_at' => $at, 'updated_at' => $at,
                    ]);
                }
                $observations[] = [
                    'batch_id' => $batchId, 'flower_id' => $flower->id, 'observation_date' => $day->toDateString(),
                    'received_date' => $day->toDateString(), 'storage_condition' => 'Chilled', 'base_unit' => $flower->product_type,
                    'stems_per_bouquet' => $count,
                    'stem_equivalent_opening_quantity' => $opening * ($count ?? 1),
                    'stem_equivalent_spoiled_quantity' => $spoiled * ($count ?? 1),
                    'opening_quantity' => $opening, 'spoiled_quantity' => $spoiled,
                    'released_quantity' => $opening - $spoiled, 'closing_quantity' => 0,
                    'is_complete' => true, 'exclusion_reason' => null, 'source' => 'SyntheticPresentationImport',
                    'collected_by' => $this->admin->id, 'verified_at' => $closedAt,
                    'created_at' => $closedAt, 'updated_at' => $closedAt,
                ];
                if (count($observations) >= 100) {
                    DB::table('batch_daily_observations')->insert($observations);
                    $observations = [];
                }
            }
            if ($observations !== []) {
                DB::table('batch_daily_observations')->insert($observations);
            }
        } finally {
            fclose($file);
        }
    }

    /** All current operational scenarios use the application's real stock, order and finance services. */
    private function operations(): void
    {
        foreach ($this->flowers as $flower) {
            app(InventoryService::class)->stockIn([
                'request_key' => (string) Str::uuid(), 'flower_id' => $flower->id,
                'quantity' => $flower->product_type === 'Stem' ? 600 : 60,
                'stems_per_bouquet' => $flower->product_type === 'Bouquet' ? self::STEM_COUNT : null,
                'unit' => $flower->product_type, 'received' => CarbonImmutable::now('Asia/Manila')->toDateString(),
                'storage_condition' => 'Chilled', 'remarks' => 'Synthetic current presentation receipt.',
            ], $this->supplier);
        }
        for ($index = 0; $index < 15; $index++) {
            $method = $index >= 12 ? 'Delivery' : 'Customer Pickup';
            $order = app(OrderService::class)->store([
                'request_key' => (string) Str::uuid(), 'client_id' => $this->clients[$index % 4]->id,
                'method' => $method, 'address' => $method === 'Delivery' ? 'Synthetic delivery address, Philippines' : null,
                'notes' => 'Synthetic presentation order '.($index + 1),
                'items' => [['flower_id' => $this->flowers[1 + $index % 4]->id, 'quantity' => 3 + $index % 4],
                    ['flower_id' => $this->flowers[26 + $index]->id, 'quantity' => 1]],
            ], $this->supplier);
            if ($index === 8) {
                continue;
            }
            $this->transition($order, 'Confirmed');
            if ($index === 9) {
                continue;
            }
            if ($index === 11) {
                $this->transition($order, 'Cancelled', ['reason' => 'Synthetic customer cancellation before fulfillment.']);

                continue;
            }
            $this->transition($order, 'Processing');
            if ($index === 10) {
                continue;
            }
            $this->transition($order, $method === 'Delivery' ? 'Ready for Delivery' : 'Ready for Pickup');
            if ($index < 7) {
                $this->payment($order, true);
                if ($index === 0) {
                    $finance = app(SalesPaymentService::class);
                    $payment = OrderPayment::where('order_id', $order->id)->firstOrFail();
                    $dto = collect($finance->data($this->admin)['payments'])->firstWhere('dbId', $payment->id);
                    $finance->refund($payment, [
                        'request_key' => (string) Str::uuid(), 'version' => $dto['version'],
                        'amount' => '50.00', 'reason' => 'Synthetic partial refund for presentation.',
                    ], $this->admin);
                }
            } elseif ($index === 7) {
                $this->payment($order, false);
            } elseif ($index >= 13) {
                $delivery = Delivery::where('order_id', $order->id)->firstOrFail();
                $this->deliveryAction($delivery, 'schedule', [
                    'scheduled_at' => CarbonImmutable::now('Asia/Manila')->addHour()->toIso8601String(),
                    'reason' => 'Synthetic scheduled route.',
                ]);
                $this->deliveryAction($delivery, 'assign', ['assigned_to' => $this->driver->id, 'reason' => 'Synthetic driver assignment.']);
                if ($index === 14) {
                    $this->deliveryAction($delivery, 'dispatch');
                }
            }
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

    private function payment(Order $order, bool $confirm): void
    {
        $finance = app(SalesPaymentService::class);
        $order = $order->fresh();
        $dto = collect($finance->data($this->admin)['orders'])->firstWhere('dbId', $order->id);
        $finance->recordPayment([
            'request_key' => (string) Str::uuid(), 'version' => $dto['version'], 'order_id' => $order->id,
            'method' => 'Cash', 'amount' => Money::format((int) $order->total_cents),
            'remarks' => 'Synthetic demo collection; no real money transferred.',
        ], $this->admin, true);
        if ($confirm) {
            $payment = OrderPayment::where('order_id', $order->id)->firstOrFail();
            $dto = collect($finance->data($this->admin)['payments'])->firstWhere('dbId', $payment->id);
            $finance->confirm($payment, [
                'request_key' => (string) Str::uuid(), 'version' => $dto['version'],
                'reason' => 'Synthetic demo receipt verification.',
            ], $this->admin);
        }
    }

    /** @param array<string, mixed> $extra */
    private function deliveryAction(Delivery $delivery, string $action, array $extra = []): void
    {
        $delivery = $delivery->fresh();
        app(DeliveryService::class)->action($delivery, [
            'action' => $action, 'request_key' => (string) Str::uuid(),
            'version' => app(DeliveryService::class)->row($delivery, $this->admin)['version'], ...$extra,
        ], $this->admin);
    }
}
