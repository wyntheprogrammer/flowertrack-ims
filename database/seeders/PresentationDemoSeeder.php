<?php

namespace Database\Seeders;

use App\Models\Client;
use App\Models\Delivery;
use App\Models\Flower;
use App\Models\FlowerPrice;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use App\Services\AuditService;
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
use ZipArchive;
use RuntimeException;

/** Reproducible synthetic data for a fresh local or testing database. */
class PresentationDemoSeeder extends Seeder
{
    private const MARKER = 'Presentation Demo v6 394 Paired Stem and Bouquet Catalog Seeded';

    private User $admin;

    private User $supplier;

    private User $driver;

    /** @var list<Client> */
    private array $clients = [];

    /** @var array<int, Flower> */
    private array $flowers = [];

    /** @var list<array{final_filename:string,category:string,flower_name:string,flower_color:string,item_type:string,pair_key:string}> */
    private array $catalogRows = [];

    private ?ZipArchive $catalogArchive = null;

    /** @var array<string, int> */
    private array $catalogImageIndexes = [];

    public function run(): void
    {
        $this->guardEnvironment();

        $markerExists = DB::table('audit_events')
            ->where('source', 'PresentationSeed')
            ->where('action', self::MARKER)
            ->exists();

        // An existing seed marker skips demo-data creation, but must not skip catalog image sync.
        if ($markerExists) {
            try {
                $this->prepareCatalogArchive();
                $this->syncCatalogImages();
                $this->command?->info('Presentation data already seeded; catalog images synchronized.');

                return;
            } finally {
                $this->catalogArchive?->close();
            }
        }

        foreach (['users', 'flowers', 'clients', 'inventory_batches', 'orders', 'batch_daily_observations', 'audit_events'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Presentation seeding requires a freshly migrated database.');
            }
        }
        $oldCarbon = Carbon::getTestNow();
        $oldImmutable = CarbonImmutable::getTestNow();
        $oldUser = Auth::user();
        try {
            $this->prepareCatalogArchive();
            $this->syncCatalogImages();
            DB::transaction(function (): void {
                Model::withoutEvents(function (): void {
                    $this->accounts();
                    Auth::setUser($this->admin);
                    $this->catalog();
                    $this->history();
                    DB::table('delivery_fee_settings')->where('id', 1)->update(['fee_cents' => 10000]);
                    $this->operations();
                    app(AuditService::class)->record(
                        module: 'Presentation Setup', action: self::MARKER,
                        description: 'Synthetic 394-product paired Stem and Bouquet presentation import completed; no actual business activity is represented.',
                        actor: $this->admin, source: 'PresentationSeed',
                    );
                });
            });
        } finally {
            $this->catalogArchive?->close();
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


    /**
     * Read and validate the exact catalog source before any database writes.
     * Local seeding imports images from the supplied ZIP; tests use a tiny mixed-type manifest fixture.
     */
    private function prepareCatalogArchive(): void
    {
        if (app()->environment('testing')) {
            $manifestPath = base_path('tests/Fixtures/flowertrack_catalog_manifest.csv');
            $contents = file_get_contents($manifestPath);
            if ($contents === false) {
                throw new RuntimeException('The presentation catalog test fixture is missing.');
            }
            $this->catalogRows = $this->parseCatalogManifest($contents);
            if (count($this->catalogRows) !== 6) {
                throw new RuntimeException('The paired presentation catalog test fixture must contain six products across Stem and Bouquet types.');
            }

            return;
        }

        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('The PHP zip extension is required to seed the FlowerTrack catalog. Enable extension=zip in php.ini and restart Apache/CLI.');
        }

        $archivePath = (string) (env('FLOWERTRACK_CATALOG_ARCHIVE')
            ?: storage_path('app/private/FlowerTrack-Images.zip'));
        $zip = new ZipArchive();
        if (! is_file($archivePath) || $zip->open($archivePath) !== true) {
            throw new RuntimeException(
                'The approved FlowerTrack catalog ZIP was not found or could not be opened. Copy it to '
                .$archivePath.' or set FLOWERTRACK_CATALOG_ARCHIVE in your .env file.'
            );
        }
        $this->catalogArchive = $zip;

        $manifestIndex = null;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = (string) $zip->getNameIndex($index);
            if (basename($entry) === 'FlowerTrack-Catalog-Manifest.csv') {
                $manifestIndex = $index;
                continue;
            }
            $filename = basename($entry);
            if (preg_match('/^[a-z0-9-]+\.(?:jpg|jpeg)$/i', $filename) === 1) {
                if (isset($this->catalogImageIndexes[$filename])) {
                    throw new RuntimeException('The catalog ZIP contains duplicate image filenames: '.$filename);
                }
                $this->catalogImageIndexes[$filename] = $index;
            }
        }

        if ($manifestIndex === null) {
            throw new RuntimeException('The catalog ZIP does not contain FlowerTrack-Catalog-Manifest.csv.');
        }

        $contents = $zip->getFromIndex($manifestIndex);
        if ($contents === false) {
            throw new RuntimeException('Unable to read the catalog manifest from the ZIP archive.');
        }

        $this->catalogRows = $this->parseCatalogManifest($contents);
        if (count($this->catalogRows) !== 394) {
            throw new RuntimeException('The approved catalog manifest must contain exactly 394 paired products; found '.count($this->catalogRows).'.');
        }

        $expectedCategoryCounts = [
            'Roses' => 252,
            'Lilies' => 48,
            'Tulips' => 26,
            'Sunflowers' => 22,
            'Gerberas' => 22,
            'Orchids' => 12,
            'Fillers' => 6,
            'Chrysanthemums' => 4,
            'Hydrangeas' => 2,
        ];
        $actualCategoryCounts = [];
        foreach ($this->catalogRows as $row) {
            $actualCategoryCounts[$row['category']] = ($actualCategoryCounts[$row['category']] ?? 0) + 1;
        }
        ksort($expectedCategoryCounts);
        ksort($actualCategoryCounts);
        if ($actualCategoryCounts !== $expectedCategoryCounts) {
            throw new RuntimeException('The catalog manifest category totals do not match the approved 394-product distribution.');
        }

        foreach ($this->catalogRows as $row) {
            if (! isset($this->catalogImageIndexes[$row['final_filename']])) {
                throw new RuntimeException('The catalog ZIP is missing image '.$row['final_filename'].'.');
            }
        }
        foreach (collect($this->catalogRows)->groupBy('pair_key') as $pairKey => $pair) {
            $stem = $pair->firstWhere('item_type', Flower::TYPE_STEM);
            $bouquet = $pair->firstWhere('item_type', Flower::TYPE_BOUQUET);
            $stemBytes = $this->catalogArchive->getFromIndex($this->catalogImageIndexes[$stem['final_filename']]);
            $bouquetBytes = $this->catalogArchive->getFromIndex($this->catalogImageIndexes[$bouquet['final_filename']]);
            if ($stemBytes === false || $bouquetBytes === false || ! hash_equals(hash('sha256', $stemBytes), hash('sha256', $bouquetBytes))) {
                throw new RuntimeException('Stem and Bouquet image files must be identical for pair '.$pairKey.'.');
            }
        }
    }

    /**
     * Synchronize the approved catalog images and remove only obsolete Mixed Flowers files.
     *
     * The manifest is fully validated before this method runs, so cleanup cannot be triggered
     * by a malformed or incomplete catalog source.
     */
    private function syncCatalogImages(): void
    {
        $disk = Storage::disk('public');
        $catalogDirectory = 'flowers/catalog';

        if ($this->catalogArchive !== null) {
            foreach ($this->catalogRows as $row) {
                $filename = $row['final_filename'];
                $imageIndex = $this->catalogImageIndexes[$filename] ?? null;
                if ($imageIndex === null) {
                    throw new RuntimeException('The catalog ZIP is missing image '.$filename.'.');
                }

                $bytes = $this->catalogArchive->getFromIndex($imageIndex);
                if ($bytes === false || ! $disk->put($catalogDirectory.'/'.$filename, $bytes)) {
                    throw new RuntimeException('Unable to synchronize catalog image '.$filename.' to public storage.');
                }
            }
        }

        // Mixed Flowers is no longer part of the approved manifest. Limit deletion to
        // that retired filename prefix; preserve every unrelated file in the directory.
        foreach ($disk->files($catalogDirectory) as $path) {
            if (str_starts_with(strtolower(basename($path)), 'mixed-flowers-')) {
                $disk->delete($path);
            }
        }
    }

    /**
     * @return list<array{final_filename:string,category:string,flower_name:string,flower_color:string,item_type:string,pair_key:string}>
     */
    private function parseCatalogManifest(string $contents): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $contents);
        rewind($stream);
        $headers = fgetcsv($stream, escape: '');
        if (! is_array($headers)) {
            fclose($stream);

            throw new RuntimeException('The catalog manifest is empty.');
        }
        $headers[0] = ltrim((string) $headers[0], "\xEF\xBB\xBF");
        $headers = array_map(fn ($header) => trim((string) $header), $headers);
        $required = ['final_filename', 'category', 'flower_name', 'flower_color', 'item_type', 'pair_key'];
        if (array_diff($required, $headers) !== []) {
            fclose($stream);

            throw new RuntimeException('The catalog manifest is missing required columns.');
        }

        $rows = [];
        $filenames = [];
        $productKeys = [];
        while (($values = fgetcsv($stream, escape: '')) !== false) {
            if (count($values) !== count($headers)) {
                continue;
            }
            $row = array_combine($headers, $values);
            if (! is_array($row)) {
                continue;
            }

            $filename = trim((string) $row['final_filename']);
            $category = trim((string) $row['category']);
            $flowerName = trim((string) $row['flower_name']);
            $itemType = trim((string) $row['item_type']);
            $pairKey = trim((string) $row['pair_key']);
            if ($filename === '' || basename($filename) !== $filename
                || preg_match('/^[a-z0-9-]+\.(?:jpg|jpeg)$/i', $filename) !== 1
                || $flowerName === '' || preg_match('/^[a-z0-9-]+$/i', $pairKey) !== 1
                || ! in_array($itemType, [Flower::TYPE_STEM, Flower::TYPE_BOUQUET], true)
                || ! in_array($category, $this->allowedCategories(), true)) {
                fclose($stream);

                throw new RuntimeException('The catalog manifest contains an invalid product type or category assignment.');
            }

            $productKey = $pairKey.'|'.$itemType;
            if (isset($filenames[$filename]) || isset($productKeys[$productKey])) {
                fclose($stream);

                throw new RuntimeException('The catalog manifest contains duplicate filenames or product names.');
            }
            $filenames[$filename] = true;
            $productKeys[$productKey] = true;
            $rows[] = [
                'final_filename' => $filename,
                'category' => $category,
                'flower_name' => $flowerName,
                'flower_color' => trim((string) ($row['flower_color'] ?? '')),
                'item_type' => $itemType,
                'pair_key' => $pairKey,
            ];
        }
        fclose($stream);

        if ($rows === []) {
            throw new RuntimeException('The catalog manifest contains no valid products.');
        }
        $pairs = [];
        foreach ($rows as $row) {
            $pairs[$row['pair_key']][$row['item_type']] = $row;
        }
        $expectedPairs = app()->environment('testing') ? 3 : 197;
        if (count($pairs) !== $expectedPairs) {
            throw new RuntimeException('The catalog must contain exactly '.$expectedPairs.' unique Stem/Bouquet pairs.');
        }
        foreach ($pairs as $pairKey => $pair) {
            if (count($pair) !== 2 || ! isset($pair[Flower::TYPE_STEM], $pair[Flower::TYPE_BOUQUET])) {
                throw new RuntimeException('Catalog pair '.$pairKey.' must contain exactly one Stem and one Bouquet.');
            }
            $stem = $pair[Flower::TYPE_STEM];
            $bouquet = $pair[Flower::TYPE_BOUQUET];
            if ($stem['category'] !== $bouquet['category']
                || mb_strtolower($this->displayName($stem['flower_name'])) !== mb_strtolower($this->displayName($bouquet['flower_name']))
                || mb_strtolower($stem['flower_color']) !== mb_strtolower($bouquet['flower_color'])) {
                throw new RuntimeException('Stem and Bouquet details do not match for catalog pair '.$pairKey.'.');
            }
        }

        return $rows;
    }

    private function allowedCategories(): array
    {
        return [
            'Roses', 'Lilies', 'Tulips', 'Sunflowers', 'Gerberas',
            'Orchids', 'Fillers', 'Chrysanthemums', 'Hydrangeas',
        ];
    }

    private function displayName(string $value): string
    {
        $words = str_replace(['-', '_'], ' ', trim($value));

        return Str::of($words)->replaceMatches('/\s+/', ' ')->title()->toString();
    }

    private function samplePriceCents(string $category, string $itemType): int
    {
        // Illustrative Philippine-peso sample prices; replace with approved supplier prices when available.
        $stemPrices = [
            'Roses' => 12000,
            'Lilies' => 18000,
            'Tulips' => 15000,
            'Sunflowers' => 9000,
            'Gerberas' => 8000,
            'Orchids' => 25000,
            'Fillers' => 5000,
            'Chrysanthemums' => 9000,
            'Hydrangeas' => 22000,
            'Others' => 10000,
        ];
        $bouquetPrices = [
            'Roses' => 75000, 'Lilies' => 90000, 'Tulips' => 85000,
            'Sunflowers' => 65000, 'Gerberas' => 60000, 'Orchids' => 110000,
            'Fillers' => 50000, 'Chrysanthemums' => 65000, 'Hydrangeas' => 100000,
        ];

        return $itemType === Flower::TYPE_STEM
            ? ($stemPrices[$category] ?? 10000)
            : ($bouquetPrices[$category] ?? 65000);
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

    private function catalog(): void
    {
        $stemProducts = [];
        $bouquetProducts = [];
        $nextCode = 1;

        foreach (collect($this->catalogRows)->groupBy('pair_key') as $pair) {
            $stemRow = $pair->firstWhere('item_type', Flower::TYPE_STEM);
            $bouquetRow = $pair->firstWhere('item_type', Flower::TYPE_BOUQUET);
            $name = $this->displayName($stemRow['flower_name']);
            $imagePath = 'flowers/catalog/'.$stemRow['final_filename'];

            $stem = Flower::create([
                'code' => 'FLW-'.str_pad((string) $nextCode++, 3, '0', STR_PAD_LEFT),
                'name' => $name,
                'category' => $stemRow['category'],
                'product_type' => Flower::TYPE_STEM,
                'minimum_stock' => 5,
                'description' => $this->descriptionFor($name, $stemRow['category'], $stemRow['flower_color'], Flower::TYPE_STEM),
                'image_path' => $imagePath,
                'status' => Flower::STATUS_ACTIVE,
            ]);
            $stemProducts[] = $stem;
            FlowerPrice::create([
                'flower_id' => $stem->id,
                'price_cents' => $this->samplePriceCents($stemRow['category'], Flower::TYPE_STEM),
            ]);

            $bouquet = Flower::create([
                'code' => 'FLW-'.str_pad((string) $nextCode++, 3, '0', STR_PAD_LEFT),
                'name' => $name,
                'category' => $bouquetRow['category'],
                'product_type' => Flower::TYPE_BOUQUET,
                'component_stem_flower_id' => $stem->id,
                'minimum_stock' => 5,
                'description' => $this->descriptionFor($name.' Bouquet', $bouquetRow['category'], $bouquetRow['flower_color'], Flower::TYPE_BOUQUET),
                'image_path' => $imagePath,
                'status' => Flower::STATUS_ACTIVE,
            ]);
            $bouquetProducts[] = $bouquet;
            FlowerPrice::create([
                'flower_id' => $bouquet->id,
                'price_cents' => $this->samplePriceCents($bouquetRow['category'], Flower::TYPE_BOUQUET),
            ]);
        }

        // Keep the first four products as bouquets and the next two as stems for the seeded order examples.
        $position = 1;
        foreach (array_slice($bouquetProducts, 0, 4) as $flower) {
            $this->flowers[$position++] = $flower;
        }
        foreach (array_slice($stemProducts, 0, 2) as $flower) {
            $this->flowers[$position++] = $flower;
        }
        foreach (array_slice($bouquetProducts, 4) as $flower) {
            $this->flowers[$position++] = $flower;
        }
        foreach (array_slice($stemProducts, 2) as $flower) {
            $this->flowers[$position++] = $flower;
        }
    }

    /**
     * Create one synthetic opening batch per product and a continuous daily series.
     * Daily releases are illustrative non-customer usage; they are not real orders or sales.
     */
    private function history(): void
    {
        $start = CarbonImmutable::parse('2026-01-01', 'Asia/Manila')->startOfDay();
        $end = CarbonImmutable::now('Asia/Manila')->startOfDay();
        if ($end->lt($start)) {
            throw new RuntimeException('The presentation history end date cannot be earlier than January 1, 2026.');
        }

        foreach ($this->flowers as $flower) {
            $unit = $flower->product_type === Flower::TYPE_STEM ? Flower::TYPE_STEM : Flower::TYPE_BOUQUET;
            $stemsPerBouquet = $unit === Flower::TYPE_BOUQUET ? 12 : null;
            // Each seeded Bouquet batch represents 250 finished bouquets containing 12 stems each.
            // Start with 3,600 raw stems, consume 3,000 into bouquets before January 1, and retain 600 standalone stems.
            $assemblyQuantity = $unit === Flower::TYPE_STEM ? 3000 : 0;
            $receiptQuantity = $unit === Flower::TYPE_STEM ? 3600 : 250;
            $openingStock = $receiptQuantity - $assemblyQuantity;
            $receivedDate = $unit === Flower::TYPE_STEM ? $start->subDay()->toDateString() : $start->toDateString();
            $receivedAt = CarbonImmutable::parse($receivedDate, 'Asia/Manila')->setTime(8, 0)->utc()->format('Y-m-d H:i:s');
            $batchId = DB::table('inventory_batches')->insertGetId([
                'flower_id' => $flower->id,
                'code' => 'TMP-'.Str::ulid(),
                'received_date' => $receivedDate,
                'received_quantity' => $receiptQuantity,
                'receiving_unit' => $unit,
                'conversion_factor' => 1,
                'stems_per_bouquet' => $stemsPerBouquet,
                'initial_quantity' => $receiptQuantity,
                'remaining_quantity' => $openingStock,
                'spoiled' => false,
                'storage_condition' => 'Chilled',
                'remarks' => 'Synthetic presentation opening stock dated January 1, 2026; not an actual supplier receipt.',
                'created_at' => $receivedAt,
                'updated_at' => $receivedAt,
            ]);
            DB::table('inventory_batches')->where('id', $batchId)->update([
                'code' => 'BAT-'.str_pad((string) $batchId, 4, '0', STR_PAD_LEFT),
            ]);

            $operationId = DB::table('inventory_operations')->insertGetId([
                'request_key' => (string) Str::uuid(),
                'payload_hash' => hash('sha256', 'synthetic-presentation-history|'.$flower->id.'|'.$start->toDateString().'|'.$end->toDateString()),
                'flower_id' => $flower->id,
                'kind' => 'SyntheticHistoryImport',
                'actor_id' => $this->admin->id,
                'actor_name' => $this->admin->name,
                'result' => json_encode(['batch_id' => $batchId, 'synthetic' => true], JSON_THROW_ON_ERROR),
                'created_at' => $receivedAt,
                'updated_at' => $receivedAt,
            ]);

            DB::table('inventory_movements')->insert([
                'operation_id' => $operationId,
                'batch_id' => $batchId,
                'flower_id' => $flower->id,
                'type' => 'Stock-In',
                'quantity' => $receiptQuantity,
                'remarks' => 'Synthetic presentation opening stock; not an actual supplier receipt.',
                'metadata' => json_encode([
                    'source' => 'SyntheticPresentation', 'synthetic' => true,
                    'receipt' => [
                        'received' => $receivedDate, 'quantity' => $receiptQuantity,
                        'unit' => $unit, 'factor' => 1, 'stems_per_bouquet' => $stemsPerBouquet,
                        'initial' => $receiptQuantity, 'remaining' => $receiptQuantity,
                        'remarks' => 'Synthetic presentation opening stock dated January 1, 2026; not an actual supplier receipt.',
                        'storage_condition' => 'Chilled',
                    ],
                ], JSON_THROW_ON_ERROR),
                'created_at' => $receivedAt,
                'updated_at' => $receivedAt,
            ]);

            if ($assemblyQuantity > 0) {
                $assemblyAt = CarbonImmutable::parse($receivedDate, 'Asia/Manila')->setTime(18, 0)->utc()->format('Y-m-d H:i:s');
                DB::table('inventory_movements')->insert([
                    'operation_id' => $operationId, 'batch_id' => $batchId, 'flower_id' => $flower->id,
                    'type' => 'Stock-Out', 'quantity' => -$assemblyQuantity,
                    'remarks' => 'Synthetic component stems consumed to assemble the matching Bouquet catalog stock.',
                    'metadata' => json_encode([
                        'reason' => 'Other use', 'source' => 'SyntheticPresentation',
                        'synthetic' => true, 'assembly' => true,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => $assemblyAt, 'updated_at' => $assemblyAt,
                ]);
            }

            $closing = $openingStock;
            $totalSpoiled = 0;
            $totalReleased = 0;
            $observations = [];
            for ($day = $start; $day->lte($end); $day = $day->addDay()) {
                $date = $day->toDateString();
                $seed = hexdec(substr(hash('sha256', $flower->code.'|'.$date), 0, 8));
                $released = $seed % 100 < 35 ? 1 : 0;
                $spoiled = $seed % 89 === 0 ? 1 : 0;
                if ($closing <= ($released + $spoiled)) {
                    $released = 0;
                    $spoiled = 0;
                }

                $opening = $closing;
                $closing -= $released + $spoiled;
                $totalReleased += $released;
                $totalSpoiled += $spoiled;
                $verifiedAt = $day->isSameDay($end)
                    ? CarbonImmutable::now('Asia/Manila')->utc()->format('Y-m-d H:i:s')
                    : $day->setTime(18, 0)->utc()->format('Y-m-d H:i:s');

                $observations[] = [
                    'batch_id' => $batchId,
                    'flower_id' => $flower->id,
                    'observation_date' => $date,
                    'received_date' => $receivedDate,
                    'storage_condition' => 'Chilled',
                    'base_unit' => $unit,
                    'stems_per_bouquet' => $stemsPerBouquet,
                    'stem_equivalent_opening_quantity' => $opening * ($stemsPerBouquet ?? 1),
                    'stem_equivalent_spoiled_quantity' => $spoiled * ($stemsPerBouquet ?? 1),
                    'opening_quantity' => $opening,
                    'spoiled_quantity' => $spoiled,
                    'released_quantity' => $released,
                    'closing_quantity' => $closing,
                    'is_complete' => true,
                    'exclusion_reason' => null,
                    'source' => 'SyntheticPresentation',
                    'collected_by' => $this->admin->id,
                    'verified_at' => $verifiedAt,
                    'created_at' => $verifiedAt,
                    'updated_at' => $verifiedAt,
                ];

                foreach ([
                    ['Spoilage', $spoiled, 'Synthetic daily spoilage; not an actual business loss.'],
                    ['Other use', $released, 'Synthetic daily release; not a customer order or sale.'],
                ] as [$reason, $quantity, $remarks]) {
                    if ($quantity > 0) {
                        DB::table('inventory_movements')->insert([
                            'operation_id' => $operationId, 'batch_id' => $batchId,
                            'flower_id' => $flower->id, 'type' => 'Stock-Out',
                            'quantity' => -$quantity, 'remarks' => $remarks,
                            'metadata' => json_encode([
                                'reason' => $reason, 'source' => 'SyntheticPresentation', 'synthetic' => true,
                            ], JSON_THROW_ON_ERROR),
                            'created_at' => $verifiedAt, 'updated_at' => $verifiedAt,
                        ]);
                    }
                }

                if (count($observations) >= 200) {
                    DB::table('batch_daily_observations')->insert($observations);
                    $observations = [];
                }
            }

            if ($observations !== []) {
                DB::table('batch_daily_observations')->insert($observations);
            }

            $closedAt = $end->setTime(18, 0)->utc()->format('Y-m-d H:i:s');
            DB::table('inventory_batches')->where('id', $batchId)->update([
                'remaining_quantity' => $closing,
                'updated_at' => $closedAt,
            ]);
            DB::table('inventory_operations')->where('id', $operationId)->update([
                'result' => json_encode([
                    'batch_id' => $batchId,
                    'synthetic' => true,
                    'start_date' => $start->toDateString(),
                    'end_date' => $end->toDateString(),
                    'opening_quantity' => $openingStock,
                    'spoiled_quantity' => $totalSpoiled,
                    'released_quantity' => $totalReleased,
                    'closing_quantity' => $closing,
                ], JSON_THROW_ON_ERROR),
                'updated_at' => $closedAt,
            ]);
        }
    }

    private function descriptionFor(string $name, string $category, string $color, string $itemType): string
    {
        $colorText = trim($color) !== '' ? trim($color).'-toned ' : '';

        $productType = $itemType === Flower::TYPE_BOUQUET ? 'single-variety bouquet' : 'single-variety stem flower';

        return "A {$colorText}{$category} {$productType} named {$name}, listed in the FlowerTrack catalog.";
    }

    /** All current operational scenarios use the application's real stock, order and finance services. */
    private function operations(): void
    {
        foreach ($this->flowers as $flower) {
            app(InventoryService::class)->stockIn([
                'request_key' => (string) Str::uuid(), 'flower_id' => $flower->id,
                'quantity' => $flower->product_type === 'Stem' ? 600 : 60,
                'unit' => $flower->product_type, 'received' => CarbonImmutable::now('Asia/Manila')->toDateString(),
                'storage_condition' => 'Chilled', 'remarks' => 'Synthetic current presentation receipt.',
                ...($flower->product_type === Flower::TYPE_BOUQUET ? ['stems_per_bouquet' => 12] : []),
            ], $this->supplier);
        }
        for ($index = 0; $index < 15; $index++) {
            $method = $index >= 12 ? 'Delivery' : 'Customer Pickup';
            $order = app(OrderService::class)->store([
                'request_key' => (string) Str::uuid(), 'client_id' => $this->clients[$index % 4]->id,
                'method' => $method, 'address' => $method === 'Delivery' ? 'Synthetic delivery address, Philippines' : null,
                'notes' => 'Synthetic presentation order '.($index + 1),
                'items' => [['flower_id' => $this->flowers[1 + $index % 4]->id, 'quantity' => 3 + $index % 4],
                    ['flower_id' => $this->flowers[5 + $index % 2]->id, 'quantity' => 1]],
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
