<?php

namespace App\Support;

use App\Models\Flower;
use App\Models\OrderItem;
use Illuminate\Support\Facades\Storage;

final class CatalogPhotos
{
    public static function forPage(bool $sales = false): array
    {
        $disk = Storage::disk('public');
        $photos = Flower::whereNotNull('image_path')->get(['code', 'name', 'image_path'])
            ->mapWithKeys(fn (Flower $flower) => [$flower->code => [
                'name' => $flower->name, 'url' => $disk->url($flower->image_path),
            ]]);

        $orders = [];
        if ($sales) {
            foreach (OrderItem::join('orders', 'orders.id', '=', 'order_items.order_id')
                ->orderBy('order_items.id')->get(['orders.code', 'order_items.flower_code', 'order_items.name']) as $item) {
                if ($photos->has($item->flower_code)) {
                    $orders[$item->code][] = ['code' => $item->flower_code, 'name' => $item->name];
                }
            }
        }

        return ['photos' => $photos, 'orders' => $orders];
    }
}
