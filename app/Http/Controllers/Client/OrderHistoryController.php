<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\FinanceOperation;
use App\Models\Order;
use App\Support\CustomerHistoryFilters;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderHistoryController extends Controller
{
    public function index(Request $request): View
    {
        $filters = new CustomerHistoryFilters($request, CustomerHistoryFilters::ORDER_STATUSES);
        $orders = $request->user()->clientProfile->orders()
            ->with('items.flower:id,image_path')
            ->when($filters->search !== '', $filters->matchOrder(...))
            ->when($filters->status !== '', fn (Builder $query) => $query->where('status', $filters->status))
            ->latest()->orderByDesc('id')->paginate(10)->appends($filters->parameters());

        return view('client.orders', compact('orders', 'filters'));
    }

    public function show(Request $request, int $order): View
    {
        $receipt = $request->user()->clientProfile->orders()
            ->with(['items.flower:id,image_path', 'payment'])->findOrFail($order);
        $delivery = Delivery::where('order_id', $receipt->id)->first();
        $photos = [];
        foreach (['delivery', 'payment'] as $type) {
            $path = $this->proofPath($receipt, $type);
            if ($path && Storage::disk('local')->exists($path)) {
                $photos[$type] = route('client.orders.proof', [$receipt, $type]);
            }
        }

        return view('client.order-confirmation', [
            'order' => $receipt, 'history' => true, 'delivery' => $delivery, 'photos' => $photos,
        ]);
    }

    // Recheck ownership on every image request, including direct links.
    public function proof(Request $request, int $order, string $type): StreamedResponse
    {
        $receipt = $request->user()->clientProfile->orders()->findOrFail($order);
        $path = $this->proofPath($receipt, $type);
        $disk = Storage::disk('local');
        abort_unless($path && $disk->exists($path), 404);

        return $disk->response($path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    private function proofPath(Order $order, string $type): ?string
    {
        if ($type === 'delivery') {
            $path = Delivery::where('order_id', $order->id)->where('status', 'Delivered')->value('proof_path');
        } elseif ($order->payment) {
            $operation = FinanceOperation::where('kind', 'delivery_payment')
                ->where('order_id', $order->id)->where('payment_id', $order->payment->id)->first();
            $path = $operation?->metadata['proof_path'] ?? null;
        }

        return isset($path) && is_string($path) && dirname($path) === $type.'-proofs' ? $path : null;
    }
}
