<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\SpoilagePredictionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class FlowerTrackForecastSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing') ||
            ! DB::table('audit_events')->where('source', 'PresentationSeed')->where('action', 'FlowerTrack 195 Seeded')->exists()) {
            throw new RuntimeException('Seed the local 195 catalog first.');
        }
        $actor = User::where('role', User::ROLE_ADMIN)->whereIn('email', [config('presentation.admin.email'), 'admin@demo.example.test'])->firstOrFail();
        $service = app(SpoilagePredictionService::class);
        $ids = DB::table('inventory_batches')->where('remaining_quantity', '>', 0)->pluck('id');
        foreach ($ids->chunk(25) as $chunk) {
            $result = $service->refresh($actor, $chunk->values()->all());
            if ($result['busy'] || $result['failed'] || $result['skipped'] || $result['insufficient']) {
                throw new RuntimeException(json_encode($result).' Check Python setup and retry this seeder.');
            }
        }
        $this->command?->info('Checked predictions for '.$ids->count().' open batches.');
    }
}
