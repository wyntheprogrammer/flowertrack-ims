<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Throwable;

class BatchDayClosingService
{
    /**
     * Runs when an administrator or supplier opens or refreshes Spoilage Prediction,
     * or before manual training and during console recovery.
     *
     * @return array{status: string, messages: array<int, string>, has_more?: bool}
     */
    public function close(bool $preview = false, ?User $actor = null, string $origin = 'Console'): array
    {
        try {
            if (! $preview && PHP_SAPI !== 'cli' && function_exists('set_time_limit')) {
                set_time_limit(180);
            }

            return $this->run($preview, $actor, $origin);
        } catch (Throwable $exception) {
            report($exception);

            return ['status' => 'failed', 'messages' => [
                'Day catch-up failed; the unfinished day remains pending for retry.',
            ]];
        }
    }

    /** @return array{status: string, messages: array<int, string>, has_more?: bool} */
    private function run(bool $preview, ?User $actor, string $origin): array
    {
        if (! Schema::hasColumn('batch_observation_closing_state', 'revision')
            || ! Schema::hasColumn('batch_daily_observations', 'source')) {
            return ['status' => 'unavailable', 'messages' => ['Day catch-up requires its migrations. Run php artisan migrate first.']];
        }

        $lock = null;
        if (! $preview) {
            $key = 'spoilage-day-closing:'.hash('sha256', config('database.default').':'.DB::connection()->getDatabaseName());
            $lock = Cache::lock($key, 3600);
            if (! $lock->get()) {
                return ['status' => 'busy', 'messages' => ['Another day-closing run is active; this run was skipped.']];
            }
        }

        try {
            $state = DB::table('batch_observation_closing_state')->where('id', 1)->first();
            if (! $state) {
                return ['status' => 'failed', 'messages' => ['Day-closing activation checkpoint is missing; restore it before closing days.']];
            }

            Validator::make((array) $state, [
                'started_on' => ['required', 'date_format:Y-m-d'],
                'next_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:started_on'],
            ])->validate();

            $through = CarbonImmutable::now(config('spoilage.observation_timezone'))->startOfDay()->subDay();
            $from = CarbonImmutable::parse($state->next_date, config('spoilage.observation_timezone'));
            if ($from->greaterThan($through)) {
                return ['status' => 'success', 'messages' => ['No completed days are pending.'], 'has_more' => false];
            }

            $limit = max(1, min(31, (int) config('spoilage.closing_catchup_days', 7)));
            $to = $from->addDays($limit - 1)->min($through);
            $fromDate = $from->toDateString();
            $toDate = $to->toDateString();
            $messages = [$preview
                ? 'PREVIEW ONLY: no observations or checkpoint changes will be written.'
                : 'Daily records are being reconciled against inventory movements through '.$toDate.'.'];

            // Rebuild each batch ledger once for the whole date range, not once per day.
            // If collection fails partway through, the checkpoint stays put and the
            // idempotent records can safely be verified again on the next refresh.
            $rows = app(BatchObservationService::class)->collect(
                $fromDate,
                $toDate,
                actor: $preview ? null : $actor,
                automatic: ! $preview,
                origin: $origin,
            );

            $byDate = collect($rows)->groupBy('date');
            for ($date = $from; $date->toDateString() <= $toDate; $date = $date->addDay()) {
                $day = $date->toDateString();
                $dayRows = $byDate->get($day, collect());
                $counts = array_count_values(array_column($dayRows->all(), 'status'));
                $messages[] = $day.': '.count($dayRows).' batch-days; '.json_encode($counts);
            }

            $nextDate = $to->addDay()->toDateString();
            if (! $preview) {
                $advanced = DB::table('batch_observation_closing_state')
                    ->where('id', 1)
                    ->where('next_date', $fromDate)
                    ->where('revision', $state->revision)
                    ->update([
                        'next_date' => $nextDate,
                        'revision' => DB::raw('revision + 1'),
                        'updated_at' => now(),
                    ]);

                if ($advanced !== 1) {
                    throw new \RuntimeException('The closing checkpoint changed during this run. Refresh again to reconcile the new inventory activity.');
                }
            }

            $hasMore = $nextDate <= $through->toDateString();
            if ($hasMore) {
                $messages[] = 'More days remain. Run Refresh Daily Records again to continue from '.$nextDate.'.';
            }

            return ['status' => 'success', 'messages' => $messages, 'has_more' => $hasMore];
        } finally {
            $lock?->release();
        }
    }
}
