<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class StemImageSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('Stem presentation images are for local and testing environments only.');
        }

        $disk = Storage::disk('public');
        $stems = DB::table('flowers')->where('product_type', 'Stem')->get();
        $added = 0;

        foreach ($stems as $stem) {
            $filename = Str::slug($stem->name).'.jpg';
            $source = database_path('data/stems/'.$filename);
            $path = 'flowers/demo-stems/'.$filename;

            if (! is_file($source) || ($stem->image_path && $stem->image_path !== $path)) {
                continue;
            }

            if (! $disk->exists($path) && ! $disk->put($path, file_get_contents($source))) {
                throw new RuntimeException("Could not install {$filename}.");
            }

            if (! $stem->image_path) {
                $added += DB::table('flowers')->where('id', $stem->id)
                    ->where('image_path', $stem->image_path)->update(['image_path' => $path]);
            }
        }

        $this->command?->info("Added photos to {$added} stems.");
    }
}
