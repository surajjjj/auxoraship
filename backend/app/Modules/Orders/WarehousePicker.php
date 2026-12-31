<?php

namespace App\Modules\Orders;

use App\Models\Order;
use App\Models\SalesChannel;
use App\Models\Warehouse;
use App\Modules\Inventory\Stock;

final class WarehousePicker
{
    /** The channel's own warehouse, then one with all items in stock, then the nearest by pincode. */
    public static function pick(Order $order, SalesChannel $channel): ?Warehouse
    {
        $all = Warehouse::where('is_active', true)->orderBy('created_at')->get();
        if ($channel->default_warehouse_id && ($w = $all->firstWhere('id', $channel->default_warehouse_id))) {
            return $w;
        }
        $pin = (string) $order->orderAddresses()->where('type', 'shipping')->value('postal_code');
        $near = fn (Warehouse $w) => -strspn($w->postal_code ^ str_pad($pin, strlen($w->postal_code)), "\0");
        $items = $order->orderItems()->whereNotNull('sku_id')->get();
        $sorted = $all->sortBy($near)->values();
        if ($items->isNotEmpty()) {
            foreach ($sorted as $w) {
                if ($items->every(fn ($i) => Stock::available($i->sku_id, $w->id) >= $i->quantity - $i->cancelled_quantity)) {
                    return $w;
                }
            }
        }

        return $sorted->first();
    }
}
