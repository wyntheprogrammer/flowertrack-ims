<?php

namespace App\Console\Commands;

use App\Models\Flower;
use App\Models\FlowerPrice;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\InventoryOperation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;
use ZipArchive;

class ImportFlowerImageCatalog extends Command
{
    protected $signature = 'flowers:import-catalog
        {archive : Path to FlowerTrack-Catalog-Bouquet-Mixed-Adjusted.zip}
        {--dry-run : Preview matching and creation without changing the database or storage}
        {--replace-existing : Retire the current catalog and activate this archive only after a complete import}';

    protected $description = 'Import the categorized FlowerTrack image catalog, with an optional safe replacement mode';

    public function handle(): int
    {
        if (! class_exists(ZipArchive::class)) {
            $this->error('The PHP zip extension is required. Enable extension=zip in php.ini and restart Apache/CLI.');

            return self::FAILURE;
        }

        $archivePath = (string) $this->argument('archive');
        if (! is_file($archivePath)) {
            $this->error("Archive not found: {$archivePath}");

            return self::FAILURE;
        }

        $zip = new ZipArchive;
        if ($zip->open($archivePath) !== true) {
            $this->error('Unable to open the ZIP archive.');

            return self::FAILURE;
        }

        try {
            $manifestIndex = $this->findManifest($zip);
            if ($manifestIndex === null) {
                $this->error('The archive does not contain FlowerTrack-Catalog-Manifest.csv.');

                return self::FAILURE;
            }

            $manifest = $zip->getFromIndex($manifestIndex);
            if ($manifest === false) {
                $this->error('Unable to read the catalog manifest.');

                return self::FAILURE;
            }

            $rows = $this->parseManifest($manifest);
            if ($rows === []) {
                $this->error('The catalog manifest is empty or invalid.');

                return self::FAILURE;
            }

            $this->info('Catalog images found in manifest: '.count($rows));
            $replaceExisting = (bool) $this->option('replace-existing');
            $mode = $this->option('dry-run') ? 'DRY RUN' : 'IMPORT';
            if ($replaceExisting) {
                $mode .= ' — SAFE REPLACEMENT';
            }
            $this->line('Mode: '.$mode);
            $existingProducts = Flower::query()->get(['id', 'code', 'name', 'product_type', 'category', 'image_path']);

            // Only products previously stored in the catalog image folder are eligible for re-matching.
            // Other products are candidates for replacement; records with transaction/inventory history are retained inactive.
            if ($replaceExisting) {
                $existingProducts = $existingProducts->filter(
                    fn (Flower $flower): bool => str_starts_with((string) $flower->image_path, 'flowers/catalog/')
                );
            }

            $existing = $existingProducts
                ->groupBy(fn (Flower $flower): string => $this->matchKey($flower->name, $flower->category));
            $legacyProducts = $replaceExisting
                ? Flower::query()->where(function ($query): void {
                    $query->whereNull('image_path')
                        ->orWhere('image_path', 'not like', 'flowers/catalog/%');
                })->get()
                : collect();
            $productsSafeToDelete = $replaceExisting
                ? $legacyProducts->filter(fn (Flower $flower): bool => ! $this->hasHistoricalReferences($flower->id))->count()
                : 0;
            $productsRetainedForHistory = $replaceExisting
                ? $legacyProducts->count() - $productsSafeToDelete
                : 0;
            $replacementProductIds = [];

            $created = 0;
            $updated = 0;
            $ambiguous = 0;
            $missingImages = 0;
            $failed = 0;

            foreach ($rows as $row) {
                $filename = basename($row['final_filename']);
                $imageIndex = $this->findImage($zip, $filename);
                if ($imageIndex === null) {
                    $this->warn("Missing image: {$filename}");
                    $missingImages++;

                    continue;
                }

                $name = $this->displayName($row['flower_name']);
                $category = trim($row['category']);
                $key = $this->matchKey($name, $category);
                $matches = $existing->get($key, collect());

                if ($matches->count() > 1) {
                    $this->warn("Ambiguous database match; left for review: {$name} ({$category})");
                    $ambiguous++;

                    continue;
                }

                $match = $matches->first();
                $imagePath = 'flowers/catalog/'.$filename;

                if ($this->option('dry-run')) {
                    if ($match) {
                        $updated++;
                        $this->line("MATCH  {$match->code}  {$name} [{$category}]");
                    } else {
                        $created++;
                        $this->line("CREATE {$name} [{$category}]");
                    }

                    continue;
                }

                $bytes = $zip->getFromIndex($imageIndex);
                if ($bytes === false) {
                    $this->warn("Unable to read image: {$filename}");
                    $failed++;

                    continue;
                }

                $oldImagePath = $match?->image_path;
                $imageExistedBeforeImport = Storage::disk('public')->exists($imagePath);
                try {
                    if (! Storage::disk('public')->put($imagePath, $bytes)) {
                        throw new RuntimeException("Unable to store {$filename} on the public disk.");
                    }

                    $this->saveCatalogFlower($match, $name, $category, $row, $imagePath, $replaceExisting);

                    if ($oldImagePath && $oldImagePath !== $imagePath) {
                        try {
                            Storage::disk('public')->delete($oldImagePath);
                        } catch (Throwable $cleanupException) {
                            report($cleanupException);
                        }
                    }

                    $importedFlower = Flower::query()->where('image_path', $imagePath)->first();
                    if ($replaceExisting && $importedFlower) {
                        $replacementProductIds[] = $importedFlower->id;
                    }

                    if ($match) {
                        $updated++;
                    } else {
                        $created++;
                        if ($importedFlower) {
                            $existing->put($key, collect([$importedFlower]));
                        }
                    }
                } catch (Throwable $exception) {
                    if (! $imageExistedBeforeImport) {
                        Storage::disk('public')->delete($imagePath);
                    }
                    report($exception);
                    $this->error("Failed {$filename}: {$exception->getMessage()}");
                    $failed++;
                }
            }

            $this->newLine();
            $this->table(
                ['Result', 'Count'],
                [
                    ['Existing products updated with images', $updated],
                    ['New Bouquet products created', $created],
                    ['Ambiguous matches requiring review', $ambiguous],
                    ['Images missing from archive', $missingImages],
                    ['Failed imports', $failed],
                    ...($replaceExisting ? [
                        ['Existing products safe to replace/delete after success', $productsSafeToDelete],
                        ['Existing products retained for transaction/inventory history', $productsRetainedForHistory],
                        ['Sample selling price', 'Category-based PHP price tiers'],
                        ['Sample opening inventory', '250 Bouquets per product'],
                    ] : []),
                ]
            );

            if ($this->option('dry-run')) {
                $this->comment($replaceExisting
                    ? 'Review the counts, then run with --replace-existing (without --dry-run) to apply the replacement.'
                    : 'Run the same command without --dry-run to apply the import.');
            } else {
                if ($replaceExisting && $failed === 0 && $missingImages === 0 && $ambiguous === 0) {
                    $deletedImagePaths = [];
                    $replacementSummary = DB::transaction(function () use ($replacementProductIds, &$deletedImagePaths): array {
                        $deleted = 0;
                        $retained = 0;
                        $legacy = Flower::query()->when(
                            $replacementProductIds !== [],
                            fn ($query) => $query->whereNotIn('id', $replacementProductIds)
                        )->lockForUpdate()->get();

                        foreach ($legacy as $oldFlower) {
                            if ($this->hasHistoricalReferences($oldFlower->id)) {
                                $oldFlower->status = Flower::STATUS_INACTIVE;
                                $oldFlower->save();
                                $retained++;

                                continue;
                            }

                            if ($oldFlower->image_path) {
                                $deletedImagePaths[] = $oldFlower->image_path;
                            }

                            FlowerPrice::query()->where('flower_id', $oldFlower->id)->delete();
                            DB::table('inventory_unit_settings')->where('flower_id', $oldFlower->id)->delete();
                            $oldFlower->delete();
                            $deleted++;
                        }

                        if ($replacementProductIds !== []) {
                            Flower::query()->whereIn('id', $replacementProductIds)
                                ->update(['status' => Flower::STATUS_ACTIVE]);
                        }

                        return ['deleted' => $deleted, 'retained' => $retained];
                    });

                    foreach (array_unique($deletedImagePaths) as $deletedImagePath) {
                        Storage::disk('public')->delete($deletedImagePath);
                    }

                    $this->info('Catalog replacement completed. Imported products are Active; unreferenced legacy products were deleted.');
                    $this->line('Legacy products deleted: '.$replacementSummary['deleted']);
                    $this->line('Legacy products retained Inactive for historical records: '.$replacementSummary['retained']);
                } elseif ($replaceExisting) {
                    $this->warn('Replacement was not finalized because the import had missing images, ambiguous matches, or failures. Existing catalog remains available; new products remain Inactive.');
                }

                $this->info($replaceExisting
                    ? 'Import completed. Sample selling prices and opening inventory were recorded for products missing those values.'
                    : 'Import completed. No selling prices or inventory quantities were created.');
                $this->comment('Run: php artisan storage:link (if the public storage symlink does not already exist).');
            }

            return $failed > 0 || $missingImages > 0 || $ambiguous > 0 ? self::FAILURE : self::SUCCESS;
        } finally {
            $zip->close();
        }
    }

    private function findManifest(ZipArchive $zip): ?int
    {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            if (basename((string) $zip->getNameIndex($index)) === 'FlowerTrack-Catalog-Manifest.csv') {
                return $index;
            }
        }

        return null;
    }

    private function findImage(ZipArchive $zip, string $filename): ?int
    {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            if (basename((string) $zip->getNameIndex($index)) === $filename) {
                return $index;
            }
        }

        return null;
    }

    private function parseManifest(string $contents): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        $headers = fgetcsv($stream);
        if (! is_array($headers)) {
            fclose($stream);

            return [];
        }

        $headers = array_map(fn ($header) => trim((string) $header), $headers);
        $required = ['final_filename', 'category', 'flower_name', 'flower_color', 'item_type'];
        if (array_diff($required, $headers) !== []) {
            fclose($stream);

            return [];
        }

        $rows = [];
        while (($values = fgetcsv($stream)) !== false) {
            if (count($values) !== count($headers)) {
                continue;
            }

            $row = array_combine($headers, $values);
            if (! $row || trim((string) $row['final_filename']) === '' || trim((string) $row['flower_name']) === '') {
                continue;
            }

            $category = trim((string) $row['category']);
            if (! in_array($category, $this->allowedCategories(), true)) {
                continue;
            }

            $rows[] = [
                'final_filename' => (string) $row['final_filename'],
                'category' => $category,
                'flower_name' => (string) $row['flower_name'],
                'flower_color' => (string) ($row['flower_color'] ?? ''),
            ];
        }

        fclose($stream);

        return $rows;
    }

    private function allowedCategories(): array
    {
        return [
            'Roses', 'Sunflowers', 'Tulips', 'Lilies', 'Carnations',
            'Gerberas', 'Fillers', 'Orchids', 'Mixed Flowers',
            'Chrysanthemums', 'Hydrangeas', 'Others',
        ];
    }

    private function displayName(string $value): string
    {
        $words = str_replace(['-', '_'], ' ', trim($value));

        return Str::of($words)->replaceMatches('/\s+/', ' ')->title()->toString();
    }

    private function matchKey(string $name, string $category): string
    {
        $normalize = fn (string $value): string => Str::of(Str::ascii($value))
            ->lower()
            ->replaceMatches('/[^a-z0-9]+/', ' ')
            ->trim()
            ->toString();

        return $normalize($category).'|'.$normalize($name);
    }

    private function samplePriceCents(string $category): int
    {
        // Illustrative Philippine-peso bouquet prices. Review and replace with actual selling prices.
        return [
            'Roses' => 65000,
            'Mixed Flowers' => 90000,
            'Lilies' => 75000,
            'Tulips' => 70000,
            'Sunflowers' => 60000,
            'Gerberas' => 60000,
            'Orchids' => 100000,
            'Fillers' => 45000,
            'Chrysanthemums' => 70000,
            'Hydrangeas' => 80000,
            'Others' => 65000,
        ][$category] ?? 65000;
    }

    private function createSampleOpeningStock(Flower $flower): void
    {
        if (InventoryBatch::query()->where('flower_id', $flower->id)->exists()
            || InventoryOperation::query()->where('flower_id', $flower->id)
                ->where('kind', 'CatalogOpeningStock')->exists()) {
            return;
        }

        $quantity = 250;
        $remarks = 'Sample opening inventory from catalog import; 250 Bouquets per product. Replace with actual received stock before live operations.';
        $operation = InventoryOperation::query()->create([
            'request_key' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'catalog-opening-stock|'.$flower->id.'|'.$quantity),
            'flower_id' => $flower->id,
            'kind' => 'CatalogOpeningStock',
            'actor_id' => null,
            'actor_name' => 'FlowerTrack Catalog Import',
            'result' => null,
        ]);

        $batch = InventoryBatch::query()->create([
            'flower_id' => $flower->id,
            'code' => 'TMP-'.Str::ulid(),
            'received_date' => now()->toDateString(),
            'received_quantity' => $quantity,
            'receiving_unit' => 'Bouquet',
            'conversion_factor' => 1,
            'initial_quantity' => $quantity,
            'remaining_quantity' => $quantity,
            'spoiled' => false,
            'remarks' => $remarks,
            'storage_condition' => null,
        ]);
        $batch->code = 'BAT-'.str_pad((string) $batch->id, 3, '0', STR_PAD_LEFT);
        $batch->save();

        InventoryMovement::query()->create([
            'operation_id' => $operation->id,
            'batch_id' => $batch->id,
            'flower_id' => $flower->id,
            'type' => 'Stock-In',
            'quantity' => $quantity,
            'remarks' => $remarks,
            'metadata' => ['source' => 'catalog_import', 'sample' => true],
        ]);

        $operation->result = ['batch_id' => $batch->id, 'sample_quantity' => $quantity];
        $operation->save();
    }

    private function hasHistoricalReferences(int $flowerId): bool
    {
        foreach ([
            'order_items',
            'inventory_batches',
            'inventory_operations',
            'inventory_movements',
            'inventory_reservations',
            'batch_daily_observations',
            'finance_operations',
        ] as $table) {
            if (DB::table($table)->where('flower_id', $flowerId)->exists()) {
                return true;
            }
        }

        return false;
    }

    private function descriptionFor(string $name, string $category, string $color): string
    {
        $color = trim($color);
        $colorText = $color !== '' ? $color.'-toned ' : '';

        return "A {$colorText}{$category} bouquet named {$name}, listed in the FlowerTrack catalog.";
    }

    /** Save the new image path and optional opening stock in one transaction. */
    private function saveCatalogFlower(?Flower $match, string $name, string $category, array $row, string $imagePath, bool $replaceExisting): void
    {
        DB::transaction(function () use ($match, $name, $category, $row, $imagePath, $replaceExisting): void {
            if ($match) {
                $flower = Flower::query()->lockForUpdate()->findOrFail($match->id);
                $flower->category = $category;
                $flower->image_path = $imagePath;
                $flower->save();
            } else {
                $flower = Flower::query()->create([
                    'code' => 'TMP-'.Str::ulid(),
                    'name' => $name,
                    'product_type' => Flower::TYPE_BOUQUET,
                    'category' => $category,
                    'minimum_stock' => 3,
                    'description' => $this->descriptionFor($name, $category, $row['flower_color']),
                    'image_path' => $imagePath,
                    'status' => $replaceExisting ? Flower::STATUS_INACTIVE : Flower::STATUS_ACTIVE,
                ]);
                $flower->code = 'FLW-'.str_pad((string) $flower->id, 3, '0', STR_PAD_LEFT);
                $flower->save();
            }

            if ($replaceExisting) {
                FlowerPrice::query()->firstOrCreate(
                    ['flower_id' => $flower->id],
                    ['price_cents' => $this->samplePriceCents($category)]
                );

                $this->createSampleOpeningStock($flower);
            }
        });
    }
}
