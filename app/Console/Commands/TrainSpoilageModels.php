<?php

namespace App\Console\Commands;

use App\Models\Flower;
use App\Services\BatchDayClosingService;
use App\Services\SpoilagePredictionService;
use App\Services\SpoilagePythonService;
use Illuminate\Console\Command;
use Throwable;

class TrainSpoilageModels extends Command
{
    protected $signature = 'spoilage:train {flower_id? : Train a single Stem product by ID}
        {--workers= : Optional positive upper limit on automatic workers}
        {--force : Retrain even when history is unchanged}';

    protected $description = 'Select and evaluate a spoilage ARIMA order using Stem-equivalent history including today’s movements';

    public function handle(SpoilagePredictionService $predictions, SpoilagePythonService $python, BatchDayClosingService $closing): int
    {
        $id = $this->argument('flower_id');
        if ($id !== null && (! ctype_digit((string) $id) || (int) $id < 1)) {
            $this->error('The flower ID must be a positive integer.');

            return self::FAILURE;
        }
        $flowers = Flower::query()->where('product_type', Flower::TYPE_STEM)
            ->when($id !== null, fn ($query) => $query->whereKey((int) $id))
            ->orderBy('id')->get();
        if ($flowers->isEmpty()) {
            $this->error('No matching Stem products were found. Bouquet products are not trained directly.');

            return self::FAILURE;
        }

        $limit = $this->option('workers');
        if ($limit !== null && (! ctype_digit((string) $limit) || (int) $limit < 1)) {
            $this->error('Use a positive integer for --workers.');

            return self::FAILURE;
        }

        $this->info('Checking completed inventory days before training...');
        do {
            $daily = $closing->close(origin: 'Manual Training');
            if ($daily['status'] !== 'success') {
                foreach ($daily['messages'] as $message) {
                    $this->error($message);
                }
                $this->error('Training stopped because daily closing did not finish.');

                return self::FAILURE;
            }
        } while ($daily['has_more'] ?? false);

        $total = $flowers->count();
        $workers = min($total, (int) ($limit ?? $total));
        if ($workers > 1) {
            $workers = min($workers, $python->trainingCapacity());
        }
        $this->info("Training {$total} stem(s) with up to {$workers} worker(s).");
        $next = $done = $trained = $skipped = $failed = $insufficient = 0;
        $active = [];
        $start = microtime(true);
        while ($next < $total || $active) {
            while ($next < $total && count($active) < $workers) {
                $active[$next] = $predictions->trainingJob($flowers[$next], $workers > 1, $this->option('force'));
                $next++;
            }
            foreach ($active as $index => $job) {
                $flower = $flowers[$index];
                $label = "[{$flower->id}] {$flower->name}";
                try {
                    if ($job->valid()) {
                        $job->next();
                        if ($job->valid()) {
                            continue;
                        }
                    }
                    $result = $job->getReturn();
                    if ($result['status'] === 'Unchanged') {
                        $this->line("{$label} — skipped (unchanged)");
                        $skipped++;
                    } elseif ($result['status'] === 'InsufficientData') {
                        $this->warn("{$label} — {$result['message']}");
                        $insufficient++;
                    } else {
                        $order = implode(', ', $result['order']);
                        $this->info("{$label} — ARIMA({$order}), test RMSE {$result['test']['RMSE_rate']}");
                        $trained++;
                    }
                } catch (Throwable $exception) {
                    report($exception);
                    $this->error("{$label} — {$exception->getMessage()}");
                    $failed++;
                }
                unset($active[$index]);
                $done++;
                $this->line(sprintf('%d/%d (%.0f%%) · %.1fs elapsed', $done, $total, 100 * $done / $total, microtime(true) - $start));
            }
            if ($active && ($next === $total || count($active) === $workers)) {
                usleep(50000);
            }
        }

        $this->info("Trained: {$trained}, skipped: {$skipped}, insufficient: {$insufficient}, failed: {$failed}");

        return $trained + $skipped > 0 && $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
