<?php

namespace App\Http\Controllers\Supplier;

use App\Http\Controllers\Controller;
use App\Models\InventoryBatch;
use App\Services\BatchDayClosingService;
use App\Services\SpoilagePredictionService;
use App\Support\CatalogPhotos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class SpoilagePredictionController extends Controller
{
    public function index(Request $request): View
    {
        $this->checkAccess($request);

        return view('supplier.spoilage-prediction', ['catalogPhotos' => CatalogPhotos::forPage()]);
    }

    // Show saved results immediately; freshness uses the complete input fingerprint.
    public function data(Request $request, SpoilagePredictionService $service): JsonResponse
    {
        $this->checkAccess($request);
        $rows = [];
        $plans = $service->plan();
        foreach ($plans as $plan) {
            $batch = $plan['batch'];
            $prediction = $plan['saved'];
            $rows[] = [
                'id' => $batch->id, 'batch' => $batch->code,
                'flowerCode' => $batch->flower->code,
                'flowerName' => $batch->flower->name,
                'category' => $batch->flower->category,
                'baseUnit' => $batch->flower->product_type,
                'remaining' => (int) $batch->remaining_quantity,
                'receivedDate' => $batch->received_date->toDateString(),
                'storageCondition' => $batch->storage_condition,
                'predictionStatus' => $prediction?->status ?? 'NotGenerated',
                'risk' => $prediction?->risk_level,
                'predictedFraction' => $prediction?->predicted_fraction !== null
                    ? (float) $prediction->predicted_fraction : null,
                'predictedQuantity' => $prediction?->predicted_quantity !== null
                    ? (float) $prediction->predicted_quantity : null,
                'openingQuantity' => $prediction?->opening_quantity,
                'asOfDate' => $prediction?->as_of_date?->toDateString(),
                'forecastEndDate' => $prediction?->forecast_end_date?->toDateString(),
                'method' => $prediction?->method,
                'ageAdjusted' => (bool) ($prediction?->metadata['age_adjusted'] ?? false),
                'historyDays' => $prediction?->history_days ?? 0,
                'message' => $prediction?->message,
                'needsRefresh' => $plan['cached'] === null,
            ];
        }

        return response()->json(['data' => $rows, 'forecasts' => $service->forecasts($plans)])->header('Cache-Control', 'no-store');
    }

    /** Close earlier days and train one group of changed stems per browser request. */
    public function trainChanged(Request $request, BatchDayClosingService $closing, SpoilagePredictionService $service): JsonResponse
    {
        $this->checkAccess($request);
        $input = $request->validate(['after' => ['required', 'integer', 'min:0']]);
        $after = (int) $input['after'];
        $timeout = (int) config('spoilage.training_timeout_seconds', 600) + 60;
        $lock = Cache::lock('spoilage-page-training', $timeout + 240);
        if (! $lock->get()) {
            return response()->json(['busy' => true]);
        }

        try {
            if ($after === 0) {
                $daily = $closing->close(actor: $request->user(), origin: 'Spoilage Page');
                if ($daily['status'] === 'busy') {
                    return response()->json(['busy' => true]);
                }
                if ($daily['status'] !== 'success') {
                    return response()->json(['message' => 'Daily closing failed. Check the Laravel log.'], 422);
                }
                if ($daily['has_more']) {
                    return response()->json(['dailyPending' => true]);
                }
            }
            if (function_exists('set_time_limit')) {
                set_time_limit($timeout);
            }

            return response()->json($service->trainNextWave($after));
        } finally {
            $lock->release();
        }
    }

    // Refresh forecasts after training, retaining the standalone refresh endpoint.
    public function refresh(
        Request $request,
        BatchDayClosingService $closing,
        SpoilagePredictionService $service
    ): JsonResponse {
        $this->checkAccess($request);

        // Complete missing or invalidated daily observations before forecasting.
        // A bounded run can be continued by pressing the same button again.
        $daily = $closing->close(actor: $request->user(), origin: 'Manual Refresh');
        if ($daily['status'] !== 'success') {
            return response()->json([
                'daily' => $daily,
                'dailyPending' => false,
                'message' => 'Daily records could not be refreshed. Check the Laravel log and retry.',
            ], $daily['status'] === 'busy' ? 409 : 422)->header('Cache-Control', 'no-store');
        }

        if ($daily['has_more'] ?? false) {
            return response()->json([
                'daily' => $daily,
                'dailyPending' => true,
                'message' => 'Some historical days remain. Refresh again to continue before updating predictions.',
            ])->header('Cache-Control', 'no-store');
        }

        $predictions = $service->refresh($request->user());

        return response()->json([
            'daily' => $daily,
            'dailyPending' => false,
            'predictions' => $predictions,
        ])->header('Cache-Control', 'no-store');
    }

    // Retain compatibility with the existing single-batch route and Tinker tests.
    public function generate(Request $request, InventoryBatch $batch, SpoilagePredictionService $service): JsonResponse
    {
        $this->checkAccess($request);
        $prediction = $service->generate($batch, $request->user());

        return response()->json([
            'message' => $prediction->status === 'Predicted' ? 'Prediction saved.' : 'Insufficient supporting history.',
            'data' => $prediction->only(['batch_id', 'status', 'risk_level', 'predicted_quantity', 'method', 'history_days', 'message']),
        ])->header('Cache-Control', 'no-store');
    }

    private function checkAccess(Request $request): void
    {
        $user = $request->user();
        abort_unless($user && $user->is_active && ! $user->must_change_password
            && in_array($user->role, ['admin', 'supplier'], true), 403);
    }
}
