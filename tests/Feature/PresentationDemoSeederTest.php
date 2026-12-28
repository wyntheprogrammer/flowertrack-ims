<?php

namespace Tests\Feature;

use App\Models\BatchDailyObservation;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\SalesRecord;
use App\Models\User;
use App\Services\SpoilagePredictionService;
use App\Support\AccountSession;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\PresentationDemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class PresentationDemoSeederTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'presentation_test',
            'database.connections.presentation_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true,
            ],
            'session.driver' => 'array', 'cache.default' => 'array',
            'hashing.bcrypt.rounds' => 4, 'spoilage.activity_collection' => false,
        ]);
        DB::purge('presentation_test');
        Carbon::setTestNow('2026-12-12 04:00:00 UTC');
        CarbonImmutable::setTestNow('2026-12-12 04:00:00 UTC');
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        DB::purge('presentation_test');
        parent::tearDown();
    }

    public function test_default_seed_installs_images_and_restores_missing_files_without_duplicate_stock(): void
    {
        Storage::fake('local');
        $disk = Storage::fake('public');
        $this->artisan('migrate:fresh', ['--seed' => true])->assertSuccessful();
        $this->assertSame(195, DB::table('flowers')->where('product_type', 'Bouquet')->whereNotNull('component_stem_flower_id')->count());
        $this->assertSame(25, DB::table('flowers')->where('product_type', 'Stem')->whereNull('image_path')->count());
        $this->assertCount(195, $disk->files('flowers/ft195'));
        $path = DB::table('flowers')->whereNotNull('image_path')->value('image_path');
        $disk->delete($path);
        $this->seed();
        $disk->assertExists($path);
        // Check the simulated losses, leaving actual risk classification to the model.
        $previousRate = 0;
        foreach (['Purple Tulip', 'Orange Tulip', 'White Tulip', 'Purple Orchid'] as $name) {
            $flowerId = DB::table('flowers')->where('name', $name)->value('id');
            $days = BatchDailyObservation::where('flower_id', $flowerId)
                ->whereDate('received_date', '2026-01-01')->orderBy('observation_date')->get();
            $this->assertCount(31, $days);
            foreach ($days->take(8) as $day) {
                $this->assertLessThan(0.01, $day->spoiled_quantity / $day->opening_quantity, $name);
            }
            $older = $days->slice(15, 7);
            $rate = $older->sum('spoiled_quantity') / $older->sum('opening_quantity');
            $this->assertGreaterThan($previousRate, $rate, $name);
            $previousRate = $rate;
        }
        $this->assertGreaterThan(0.16, $previousRate);

        $this->assertSame(213, InventoryBatch::where('remaining_quantity', '>', 0)->count());
        $this->assertSame(3, InventoryBatch::where('spoiled', true)->count());
        $this->assertSame(3, InventoryBatch::whereColumn('initial_quantity', 'remaining_quantity')->count());
        $this->assertGreaterThan(50, InventoryBatch::whereDate('received_date', '2026-12-01')->distinct()->count('remaining_quantity'));
        foreach ([
            'orders' => ['Pending', 'Confirmed', 'Processing', 'Ready for Pickup', 'Ready for Delivery', 'Out for Delivery', 'Delivered', 'Completed', 'Cancelled'],
            'deliveries' => ['Pending', 'Scheduled', 'Rescheduled', 'Assigned', 'Out for Delivery', 'Failed', 'Cancelled', 'Delivered'],
            'order_payments' => ['Pending', 'Confirmed', 'Refunded'],
            'flowers' => ['Active', 'Inactive'],
            'inventory_reservations' => ['Active', 'Released', 'Consumed'],
        ] as $table => $statuses) {
            $this->assertEqualsCanonicalizing($statuses, DB::table($table)->distinct()->pluck('status')->all());
        }
        $this->assertSame(12, SalesRecord::all()->map(fn ($sale) => $sale->completed_at->format('Y-m'))->unique()->count());
        $this->assertFalse(InventoryMovement::where('remarks', 'like', '%synthetic%')
            ->orWhere('remarks', 'like', '%demo%')->exists());
        $issues = InventoryMovement::where('metadata->reason', 'Customer order')->get()
            ->groupBy('metadata.order_code');
        $sales = Order::with(['items', 'payment', 'sale'])->where('stocked_out', true)->get();
        $this->assertEqualsCanonicalizing($sales->pluck('code')->all(), $issues->keys()->all());
        foreach ($sales as $order) {
            $this->assertSame($order->total_cents, $order->payment->amount_cents);
            $this->assertSame($order->total_cents, $order->sale->total_cents);
            foreach ($order->items as $item) {
                $lines = $issues[$order->code]->where('flower_id', $item->flower_id);
                $this->assertSame($item->quantity, -$lines->sum('quantity'));
                $this->assertTrue($lines->first()->created_at->isSameDay($order->payment->created_at));
            }
        }
        $this->assertSame(3, DB::table('order_payments')->distinct()->count('method'));
        $this->assertSame(2, DB::table('audit_events')->distinct()->count('result'));
        $this->assertTrue(User::where('role', User::ROLE_CLIENT)->where('is_active', false)->exists());
        Storage::disk('local')->assertExists(DB::table('deliveries')->where('status', 'Delivered')->value('proof_path'));
        foreach (['clients', 'users', 'orders', 'deliveries', 'order_payments', 'audit_events'] as $table) {
            $this->assertGreaterThan(1, DB::table($table)->selectRaw('date(created_at)')->distinct()->get()->count(), $table);
        }
        $this->assertGreaterThan(1, SalesRecord::all()->pluck('completed_at')->map(fn ($at) => $at->toDateString())->unique()->count());
        $this->assertSame(220, BatchDailyObservation::where('is_complete', false)->count());
        $this->assertSame(220 * 12, InventoryBatch::count());
        for ($month = 1; $month <= 12; $month++) {
            $this->assertSame(220, InventoryBatch::whereDate('received_date', sprintf('2026-%02d-01', $month))->distinct()->count('flower_id'));
        }
        $this->assertSame(0, InventoryBatch::whereDate('received_date', '<', '2026-12-01')->where('remaining_quantity', '>', 0)->count());
        $this->assertSame(0, BatchDailyObservation::whereRaw('opening_quantity - spoiled_quantity - released_quantity <> closing_quantity')->count());
        $this->assertCount(25, app(SpoilagePredictionService::class)->pendingStems(0));
        $ledger = DB::table('inventory_movements')->selectRaw('batch_id, SUM(quantity) AS balance')->groupBy('batch_id');
        $this->assertSame(0, DB::table('inventory_batches as b')->leftJoinSub($ledger, 'm', 'm.batch_id', '=', 'b.id')
            ->whereNull('m.balance')->orWhereColumn('m.balance', '<>', 'b.remaining_quantity')->count());
        $this->assertSame(220 * 345, BatchDailyObservation::where('is_complete', true)->count());

        $admin = User::where('role', User::ROLE_ADMIN)->firstOrFail();
        $this->actingAs($admin)->withSession([AccountSession::KEY => AccountSession::signature($admin)]);
        $finance = app(\App\Services\SalesPaymentService::class)->data($admin);
        foreach (['GC-240021' => 'GCash', 'BT-240022' => 'Bank Transfer'] as $ref => $method) {
            $payment = collect($finance['payments'])->firstWhere('reference', $ref);
            $this->assertSame($method, $payment['method']);
            $this->assertSame('Pending', $payment['status']);
            $order = collect($finance['orders'])->firstWhere('id', $payment['orderId']);
            $this->get($payment['proofUrl'])->assertOk()->assertHeader('Content-Type', 'image/png');
            $this->get($order['deliveryProofUrl'])->assertOk();
        }
        $inventory = $this->getJson(route('supplier.inventory.data'))->assertOk()->assertJsonMissingPath('data.movements');
        $this->assertEqualsCanonicalizing(['Normal', 'Low Stock', 'Out of Stock'], array_values(array_unique(array_column($inventory->json('data.flowers'), 'stockStatus'))));
        $this->getJson(route('supplier.batches.data'))->assertOk()->assertJsonMissingPath('data.batches.0.history');
        $batch = InventoryBatch::firstOrFail();
        $this->getJson(route('supplier.batches.history', $batch))->assertOk()
            ->assertJsonCount($batch->movements()->count(), 'data.history');
        $this->getJson(route('supplier.inventory.movements', ['flower_id' => $batch->flower_id]))->assertOk()
            ->assertJsonCount(DB::table('inventory_movements')->where('flower_id', $batch->flower_id)->count(), 'data');
        $this->getJson(route('supplier.inventory.movements', ['search' => $batch->code, 'length' => 5, 'start' => 5]))
            ->assertOk()->assertJsonCount(5, 'data')->assertJsonPath('data.0.batch', $batch->code);
        $this->getJson(route('supplier.inventory.movements', ['length' => 500]))->assertUnprocessable();
    }

    public function test_seed_is_reproducible_coherent_and_demo_accounts_use_normal_login(): void
    {
        $this->artisan('migrate:fresh', ['--seeder' => PresentationDemoSeeder::class])->assertSuccessful();
        $this->assertSame(7, User::count());
        $this->assertSame(6, DB::table('flowers')->count());
        $this->assertSame(3, DB::table('flowers')->where('product_type', 'Bouquet')->count());
        $this->assertSame(3, DB::table('flowers')->where('product_type', 'Stem')->count());
        $this->assertSame(3, DB::table('flowers')->where('product_type', 'Bouquet')->whereNotNull('component_stem_flower_id')->count());
        $this->assertSame(0, DB::table('flowers')->where('category', 'Mixed Flowers')->count());
        $this->assertSame(6, DB::table('flower_prices')->count());
        foreach (DB::table('flowers')->where('product_type', 'Bouquet')->get() as $bouquetFlower) {
            $stemFlower = DB::table('flowers')->find($bouquetFlower->component_stem_flower_id);
            $this->assertSame('Stem', $stemFlower->product_type);
            $this->assertSame($stemFlower->name, $bouquetFlower->name);
            $this->assertSame($stemFlower->category, $bouquetFlower->category);
            $this->assertSame($stemFlower->image_path, $bouquetFlower->image_path);
            $batch = InventoryBatch::where('flower_id', $bouquetFlower->id)->firstOrFail();
            $this->assertSame(12, (int) $batch->stems_per_bouquet);
            $observation = BatchDailyObservation::where('batch_id', $batch->id)->orderBy('observation_date')->firstOrFail();
            $this->assertSame($observation->opening_quantity * 12, $observation->stem_equivalent_opening_quantity);
            $this->assertSame($observation->spoiled_quantity * 12, $observation->stem_equivalent_spoiled_quantity);
        }
        $stemFlower = DB::table('flowers')->where('product_type', 'Stem')->firstOrFail();
        $stemBatch = InventoryBatch::where('flower_id', $stemFlower->id)->firstOrFail();
        $stemPlan = app(SpoilagePredictionService::class)->plan([$stemBatch->id]);
        $this->assertArrayHasKey($stemBatch->id, $stemPlan);
        $this->assertSame(3600, $stemPlan[$stemBatch->id]['payload']['history'][0]['opening_quantity']);
        $bouquetBatch = InventoryBatch::whereIn('flower_id', DB::table('flowers')
            ->where('component_stem_flower_id', $stemFlower->id)->select('id'))->firstOrFail();
        $bouquetPlan = app(SpoilagePredictionService::class)->plan([$bouquetBatch->id]);
        $this->assertArrayHasKey($bouquetBatch->id, $bouquetPlan);
        $this->assertSame($stemFlower->id, $bouquetPlan[$bouquetBatch->id]['training_flower_id']);
        $this->assertSame(3600, $bouquetPlan[$bouquetBatch->id]['payload']['history'][0]['opening_quantity']);
        $this->assertSame(2076, BatchDailyObservation::count());
        $this->assertSame(0, BatchDailyObservation::where('source', '!=', 'SyntheticPresentation')->count());
        $this->assertSame(15, Order::count());
        $this->assertSame(7, SalesRecord::count());
        $this->assertSame(7, Order::where('status', 'Completed')->count());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        $this->assertSame(0, DB::table('batch_spoilage_predictions')->count());
        $this->assertSame(0, DB::table('flowers')->whereNotNull('spoilage_model')->count());
        $this->assertSame(0, BatchDailyObservation::where('opening_quantity', '<=', 0)
            ->orWhereColumn('spoiled_quantity', '>', 'opening_quantity')->count());
        $this->assertSame(0, BatchDailyObservation::whereRaw('opening_quantity != spoiled_quantity + released_quantity + closing_quantity')->count());
        foreach (InventoryBatch::all() as $batch) {
            $this->assertSame((int) $batch->remaining_quantity,
                (int) DB::table('inventory_movements')->where('batch_id', $batch->id)->sum('quantity'));
        }
        foreach (DB::table('batch_daily_observations')->select('flower_id')
            ->selectRaw('COUNT(*) AS days, MIN(observation_date) AS first_day, MAX(observation_date) AS last_day')
            ->groupBy('flower_id')->get() as $series) {
            $this->assertSame(346, (int) $series->days);
            $this->assertSame('2026-01-01', $series->first_day);
            $this->assertSame('2026-12-12', $series->last_day);
        }
        $counts = [InventoryBatch::count(), DB::table('inventory_movements')->count(), Order::count()];
        DB::table('cache')->delete();
        $this->seed(PresentationDemoSeeder::class);
        $this->assertSame($counts, [InventoryBatch::count(), DB::table('inventory_movements')->count(), Order::count()]);
        foreach (['admin', 'supplier', 'client1'] as $login) {
            $user = User::where('email', $login.'@demo.example.test')->firstOrFail();
            $this->assertNotSame('123', $user->getRawOriginal('password'));
            $this->assertTrue(Hash::check('123', $user->password));
            $this->assertFalse($user->must_change_password);
            $route = $login === 'client1' ? 'client.login.store' : 'login.store';
            $this->post(route($route), ['email' => $user->email, 'password' => '123'])->assertRedirect();
            $this->assertAuthenticatedAs($user);
            if ($login === 'client1') {
                $this->get(route('supplier.inventory'))->assertForbidden();
            } else {
                $this->get(route('supplier.inventory'))->assertOk();
            }
            $this->post(route('logout'))->assertRedirect();
            $this->assertGuest();
        }
    }

    public function test_existing_seed_marker_still_synchronizes_catalog_and_removes_only_obsolete_mixed_images(): void
    {
        Storage::fake('public');
        $this->artisan('migrate:fresh', ['--seeder' => PresentationDemoSeeder::class])->assertSuccessful();

        $disk = Storage::disk('public');
        $disk->put('flowers/catalog/mixed-flowers-green-amber-bliss.jpeg', 'obsolete');
        $disk->put('flowers/catalog/mixed-flowers-green-amber-ripple.jpeg', 'obsolete');
        $disk->put('flowers/catalog/mixed-flowers-green-coral-cascade.jpeg', 'obsolete');
        $disk->put('flowers/catalog/keep-this-image.jpeg', 'unrelated');

        $countsBefore = [
            DB::table('flowers')->count(),
            DB::table('inventory_batches')->count(),
            DB::table('inventory_movements')->count(),
            DB::table('orders')->count(),
        ];

        $this->seed(PresentationDemoSeeder::class);

        $disk->assertMissing('flowers/catalog/mixed-flowers-green-amber-bliss.jpeg');
        $disk->assertMissing('flowers/catalog/mixed-flowers-green-amber-ripple.jpeg');
        $disk->assertMissing('flowers/catalog/mixed-flowers-green-coral-cascade.jpeg');
        $disk->assertExists('flowers/catalog/keep-this-image.jpeg');

        $this->assertSame($countsBefore, [
            DB::table('flowers')->count(),
            DB::table('inventory_batches')->count(),
            DB::table('inventory_movements')->count(),
            DB::table('orders')->count(),
        ]);
    }

    public function test_seed_refuses_nonempty_database_without_deleting_anything(): void
    {
        $this->artisan('migrate')->assertSuccessful();
        $user = User::factory()->create();
        try {
            $this->seed(PresentationDemoSeeder::class);
            $this->fail('Existing accounts must never be overwritten.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('freshly migrated database', $exception->getMessage());
        }
        $this->assertSame(1, User::count());
        $this->assertSame($user->email, $user->fresh()->email);
        $this->assertSame(0, InventoryBatch::count());
    }

    public function test_catalog_fixture_contains_three_complete_stem_and_bouquet_pairs(): void
    {
        $file = fopen(base_path('tests/Fixtures/flowertrack_catalog_manifest.csv'), 'r');
        $this->assertSame(['final_filename', 'category', 'flower_name', 'flower_color', 'item_type', 'pair_key'], fgetcsv($file, escape: ''));
        $pairs = [];
        $count = 0;
        while (($row = fgetcsv($file, escape: '')) !== false) {
            $this->assertContains($row[4], ['Stem', 'Bouquet']);
            $this->assertNotSame('Mixed Flowers', $row[1]);
            $this->assertArrayNotHasKey($row[4], $pairs[$row[5]] ?? []);
            $pairs[$row[5]][$row[4]] = [$row[1], $row[2], $row[3]];
            $count++;
        }
        fclose($file);
        $this->assertSame(6, $count);
        $this->assertCount(3, $pairs);
        foreach ($pairs as $pair) {
            $this->assertCount(2, $pair);
            $this->assertArrayHasKey('Stem', $pair);
            $this->assertArrayHasKey('Bouquet', $pair);
            $this->assertSame($pair['Stem'], $pair['Bouquet']);
        }
    }
}
