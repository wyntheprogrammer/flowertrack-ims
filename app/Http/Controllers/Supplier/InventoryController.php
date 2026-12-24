<?php

namespace App\Http\Controllers\Supplier;

use App\Http\Controllers\Controller;
use App\Http\Requests\CorrectReceiptRequest;
use App\Http\Requests\StockInRequest;
use App\Http\Requests\StockOutRequest;
use App\Http\Requests\UpdateInventoryUnitsRequest;
use App\Models\Flower;
use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\InventoryUnitSetting;
use App\Services\InventoryService;
use App\Support\CatalogPhotos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class InventoryController extends Controller
{
    /**
     * Display the approved Inventory Management screen.
     */
    public function index(): View
    {
        return view('supplier.inventory', ['catalogPhotos' => CatalogPhotos::forPage()]);
    }

    /**
     * Map a database snapshot to the approved UI without sample orders or sample stock.
     */
    public function data(): JsonResponse
    {
        $data = DB::transaction(function (): array {
            $flowers = Flower::query()->orderBy('id')->get();
            $byId = $flowers->keyBy('id');
            $settings = InventoryUnitSetting::query()->get()->keyBy('flower_id');
            $batches = InventoryBatch::query()->orderBy('received_date')->orderBy('id')->get();
            // Sum physical stock first. Reservations reduce availability, not the batch balance.
            $onHand = [];
            foreach ($batches as $batch) {
                if ($batch->spoiled) {
                    continue;
                }

                $flowerId = $batch->flower_id;
                $onHand[$flowerId] = ($onHand[$flowerId] ?? 0) + (int) $batch->remaining_quantity;
            }
            $reservations = InventoryReservation::query()->where('status', 'Active')
                ->select('flower_id')->selectRaw('SUM(quantity) AS total')
                ->groupBy('flower_id')->get()->keyBy('flower_id');

            return [
                'flowers' => $flowers->map(function (Flower $flower) use ($settings, $onHand, $reservations): array {
                    $units = $settings->get($flower->id);
                    $physical = $onHand[$flower->id] ?? 0;
                    $reserved = (int) ($reservations->get($flower->id)?->total ?? 0);
                    $available = $physical - $reserved;

                    return [
                        'id' => $flower->id,
                        'code' => $flower->code,
                        'name' => $flower->name,
                        'category' => $flower->category,
                        'minimum' => (int) $flower->minimum_stock,
                        'itemType' => $flower->product_type,
                        'componentStemId' => $flower->component_stem_flower_id,
                        'baseUnit' => $flower->product_type,
                        'units' => $flower->product_type === 'Bouquet' ? ['Bouquet' => 1] : [
                            'Stem' => 1,
                            'Bunch' => (int) ($units?->bunch_factor ?? 10),
                            'Bundle' => (int) ($units?->bundle_factor ?? 20),
                            'Box' => (int) ($units?->box_factor ?? 100),
                        ],
                        'status' => $flower->status,
                        'onHand' => $physical,
                        'reserved' => $reserved,
                        'available' => $available,
                        'stockStatus' => InventoryService::stockStatus($available, (int) $flower->minimum_stock),
                    ];
                })->values()->all(),
                'batches' => $batches->map(function (InventoryBatch $batch) use ($byId): array {
                    return [
                        'dbId' => $batch->id,
                        'id' => $batch->code,
                        'flower' => $byId->get($batch->flower_id)->code,
                        'flowerId' => $batch->flower_id,
                        'initial' => (int) $batch->initial_quantity,
                        'remaining' => (int) $batch->remaining_quantity,
                        'received' => $batch->received_date->format('Y-m-d'),
                        'quantity' => (int) $batch->received_quantity,
                        'unit' => $batch->receiving_unit,
                        'factor' => (int) $batch->conversion_factor,
                        'stemsPerBouquet' => $batch->stems_per_bouquet === null ? null : (int) $batch->stems_per_bouquet,
                        'remarks' => $batch->remarks ?? '',
                        'storage_condition' => $batch->storage_condition,
                        'spoiled' => (bool) $batch->spoiled,
                    ];
                })->values()->all(),
            ];
        });

        return response()->json(['data' => $data]);
    }

    /** Load the requested inventory history page or one flower’s movement details. */
    public function movements(Request $request): JsonResponse
    {
        $request->validate([
            'flower_id' => 'sometimes|integer|min:1',
            'search' => 'nullable|string|max:200',
            'start' => 'sometimes|integer|min:0',
            'length' => 'sometimes|integer|between:1,50',
            'column' => 'sometimes|integer|between:0,5',
            'direction' => 'sometimes|in:asc,desc',
        ]);

        $query = InventoryMovement::query()
            ->join('inventory_batches as b', 'b.id', '=', 'inventory_movements.batch_id')
            ->join('flowers as f', 'f.id', '=', 'inventory_movements.flower_id')
            ->leftJoin('inventory_operations as o', 'o.id', '=', 'inventory_movements.operation_id')
            ->select('inventory_movements.id', 'inventory_movements.created_at', 'inventory_movements.type',
                'inventory_movements.quantity', 'inventory_movements.remarks', 'b.code as batch_code',
                'f.code as flower_code', 'f.name as flower_name', 'f.product_type', 'o.actor_name');

        if ($request->has('flower_id')) {
            $query->where('inventory_movements.flower_id', $request->integer('flower_id'))->orderByDesc('inventory_movements.id');
        } else {
            $columns = ['inventory_movements.created_at', 'f.name', 'inventory_movements.type',
                'inventory_movements.quantity', 'inventory_movements.remarks', 'o.actor_name'];
            $total = InventoryMovement::count();
            $search = trim((string) $request->query('search'));
            if ($search !== '') {
                $localDate = DB::getDriverName() === 'sqlite'
                    ? "datetime(inventory_movements.created_at, '+8 hours')"
                    : 'DATE_ADD(inventory_movements.created_at, INTERVAL 8 HOUR)';
                foreach (preg_split('/\s+/', $search) as $term) {
                    $query->where(function ($part) use ($columns, $term, $localDate): void {
                        $part->whereRaw("$localDate LIKE ?", ["%$term%"]);
                        foreach ([...array_slice($columns, 1), 'b.code', 'f.code', 'f.product_type'] as $field) {
                            $part->orWhere($field, 'like', "%$term%");
                        }
                    });
                }
            }
            $filtered = $search === '' ? $total : (clone $query)->count();
            $direction = $request->query('direction', 'desc');
            $query->orderBy($columns[$request->integer('column')], $direction)
                ->orderBy('inventory_movements.id', $direction)
                ->offset($request->integer('start'))->limit($request->integer('length', 5));
        }

        $rows = $query->get()->map(fn (InventoryMovement $movement): array => [
            'id' => $movement->id,
            'batch' => $movement->batch_code,
            'flower' => $movement->flower_code,
            'name' => $movement->flower_name,
            'unit' => $movement->product_type,
            'type' => $movement->type,
            'quantity' => (int) $movement->quantity,
            'remarks' => $movement->remarks ?? '',
            'date' => $movement->created_at->setTimezone('Asia/Manila')->format('Y-m-d H:i:s'),
            'user' => $movement->actor_name ?? 'Unknown user',
        ]);

        return response()->json(['data' => $rows, 'recordsTotal' => $total ?? $rows->count(),
            'recordsFiltered' => $filtered ?? $rows->count()]);
    }

    /**
     * Receive an active item's new physical stock.
     */
    public function stockIn(StockInRequest $request, InventoryService $inventory): JsonResponse
    {
        return response()->json([
            'message' => 'Stock received successfully.',
            'result' => $inventory->stockIn($request->validated(), $request->user()),
        ], 201);
    }

    /**
     * Correct a receipt while retaining the signed append-only movement history.
     */
    public function correctReceipt(CorrectReceiptRequest $request, InventoryBatch $batch, InventoryService $inventory): JsonResponse
    {
        return response()->json([
            'message' => 'Receipt correction recorded successfully.',
            'result' => $inventory->correctReceipt($batch, $request->validated(), $request->user()),
        ]);
    }

    /**
     * Record manual other-use or spoilage deductions from unreserved stock.
     */
    public function stockOut(StockOutRequest $request, InventoryService $inventory): JsonResponse
    {
        return response()->json([
            'message' => 'Stock-out recorded successfully.',
            'result' => $inventory->stockOut($request->validated(), $request->user()),
        ]);
    }

    /**
     * Save stem receiving settings for future receipts only.
     */
    public function updateUnits(UpdateInventoryUnitsRequest $request, Flower $flower, InventoryService $inventory): JsonResponse
    {
        return response()->json([
            'message' => 'Receiving units updated. Existing receipt conversions are unchanged.',
            'result' => $inventory->updateUnits($flower, $request->validated()),
        ]);
    }
}
