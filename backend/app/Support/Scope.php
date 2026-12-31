<?php

namespace App\Support;

use App\Models\Order;
use App\Models\SalesChannel;
use App\Models\Shipment;
use Illuminate\Database\Eloquent\Builder;

/** Limits what the person or API key may see: their warehouses, and only test data for a sandbox key. */
final class Scope
{
    public const SANDBOX = 'Sandbox API';

    public static function orders(): Builder
    {
        $a = Actor::current();

        return Order::query()->when($a->warehouseScope, fn ($q) => $q->where(fn ($x) => $x->whereIn('orders.warehouse_id', $a->warehouseScope)->orWhereNull('orders.warehouse_id')))
            ->when(self::sandbox(), fn ($q) => $q->where('orders.sales_channel_id', self::sandboxChannel()->id));
    }

    public static function shipments(): Builder
    {
        $a = Actor::current();

        return Shipment::query()->when($a->warehouseScope, fn ($q) => $q->whereIn('shipments.warehouse_id', $a->warehouseScope))
            ->when(self::sandbox(), fn ($q) => $q->whereIn('shipments.order_id', Order::where('sales_channel_id', self::sandboxChannel()->id)->select('id')));
    }

    public static function warehouse(string $id): void
    {
        $s = Actor::current()->warehouseScope;
        if ($s && ! in_array($id, $s, true)) {
            throw new Problem(403, 'warehouse_not_allowed', 'You may not work with this warehouse.');
        }
    }

    public static function sandbox(): bool
    {
        $a = Actor::current();

        return $a->type === 'api_client' && $a->environment === 'sandbox';
    }

    public static function sandboxChannel(): SalesChannel
    {
        return SalesChannel::firstOrCreate(['name' => self::SANDBOX], ['type' => 'api']);
    }
}
