<?php

namespace App\Console\Commands;

use App\Models\Flower;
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
        {--dry-run : Preview matching and creation without changing the database or storage}';

    protected $description = 'Import the categorized FlowerTrack image catalog and create missing bouquet products';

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

        $zip = new ZipArchive();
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
            $this->line('Mode: '.($this->option('dry-run') ? 'DRY RUN — no changes will be saved' : 'IMPORT'));

            $existing = Flower::query()->get(['id', 'code', 'name', 'product_type', 'category', 'image_path'])
                ->groupBy(fn (Flower $flower): string => $this->matchKey($flower->name, $flower->category));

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
                try {
                    if (! Storage::disk('public')->put($imagePath, $bytes)) {
                        throw new RuntimeException("Unable to store {$filename} on the public disk.");
                    }

                    DB::transaction(function () use ($match, $name, $category, $row, $imagePath): void {
                        if ($match) {
                            $flower = Flower::query()->lockForUpdate()->findOrFail($match->id);
                            $flower->category = $category;
                            $flower->image_path = $imagePath;
                            $flower->save();

                            return;
                        }

                        $flower = Flower::query()->create([
                            'code' => 'TMP-'.Str::ulid(),
                            'name' => $name,
                            'product_type' => Flower::TYPE_BOUQUET,
                            'category' => $category,
                            'minimum_stock' => 1,
                            'description' => $this->descriptionFor($name, $category, $row['flower_color']),
                            'image_path' => $imagePath,
                            'status' => Flower::STATUS_ACTIVE,
                        ]);
                        $flower->code = 'FLW-'.str_pad((string) $flower->id, 3, '0', STR_PAD_LEFT);
                        $flower->save();
                    });

                    if ($oldImagePath && $oldImagePath !== $imagePath) {
                        try {
                            Storage::disk('public')->delete($oldImagePath);
                        } catch (Throwable $cleanupException) {
                            report($cleanupException);
                        }
                    }

                    if ($match) {
                        $updated++;
                    } else {
                        $created++;
                        $existing->put($key, collect([Flower::query()->where('image_path', $imagePath)->first()]));
                    }
                } catch (Throwable $exception) {
                    Storage::disk('public')->delete($imagePath);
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
                ]
            );

            if ($this->option('dry-run')) {
                $this->comment('Run the same command without --dry-run to apply the import.');
            } else {
                $this->info('Import completed. No selling prices or inventory quantities were created.');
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

    private function descriptionFor(string $name, string $category, string $color): string
    {
        $color = trim($color);
        $colorText = $color !== '' ? $color.'-toned ' : '';

        return "A {$colorText}{$category} bouquet named {$name}, listed in the FlowerTrack catalog.";
    }
}
