<?php

namespace App\Modules\Inventory;

use App\Models\InventoryLevel;
use App\Models\InventoryMovement;
use App\Models\InventoryReservation;
use App\Models\Location;
use App\Models\Order;
use App\Models\Sku;
use App\Models\Warehouse;
use App\Modules\Events\Outbox;
use App\Support\Actor;
use App\Support\Problem;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

/** Every change to stock goes through move(), which writes the movement and the level together. */
final class Stock
{
    public static function defaultLocation(string $warehouseId): Location
    {
        return Location::firstOrCreate(['warehouse_id' => $warehouseId, 'code' => 'MAIN'], ['type' => 'bin', 'is_pickable' => true]);
    }

    public static function quarantine(string $warehouseId): Location
    {
        return Location::firstOrCreate(['warehouse_id' => $warehouseId, 'code' => 'QUARANTINE'], ['type' => 'quarantine', 'is_pickable' => false]);
    }

    public static function available(string $skuId, ?string $warehouseId = null): int
    {
        return (int) InventoryLevel::where('sku_id', $skuId)->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->whereIn('location_id', Location::where('is_pickable', true)->select('id'))->sum(DB::raw('on_hand - reserved'));
    }

    public static function move(Sku $sku, Location $l, int $quantity, string $reason, ?string $refType = null, ?string $refId = null): InventoryLevel
    {
        return DB::transaction(function () use ($sku, $l, $quantity, $reason, $refType, $refId) {
            InventoryLevel::firstOrCreate(['location_id' => $l->id, 'sku_id' => $sku->id], ['warehouse_id' => $l->warehouse_id]);
            $v = InventoryLevel::where('location_id', $l->id)->where('sku_id', $sku->id)->lockForUpdate()->firstOrFail();
            if ($reason === 'damage') {
                // Damaged pieces leave the sellable count and are counted apart.
                $n = abs($quantity);
                if ($v->on_hand - $v->reserved < $n) {
                    throw Problem::conflict('not_enough_stock', 'Only '.($v->on_hand - $v->reserved)." free pieces of {$sku->code} are here.");
                }
                $v->update(['on_hand' => $v->on_hand - $n, 'damaged' => $v->damaged + $n, 'lock_version' => $v->lock_version + 1]);
                $quantity = -$n;
            } else {
                if ($v->on_hand + $quantity < $v->reserved) {
                    throw Problem::conflict('not_enough_stock', 'Only '.($v->on_hand - $v->reserved)." free pieces of {$sku->code} are here.");
                }
                $v->update(['on_hand' => $v->on_hand + $quantity, 'lock_version' => $v->lock_version + 1]);
            }
            InventoryMovement::create(['sku_id' => $sku->id, 'location_id' => $l->id, 'quantity' => $quantity, 'reason' => $reason, 'reference_type' => $refType, 'reference_id' => $refId, 'actor_id' => Actor::current()->userId()]);
            $free = self::available($sku->id);
            Outbox::emit('inventory.changed', $sku, ['sku_id' => $sku->id, 'sku' => $sku->code, 'warehouse_id' => $l->warehouse_id, 'location_id' => $l->id, 'change' => $quantity, 'reason' => $reason, 'available' => $free]);
            $limit = (int) Settings::get('low_stock_at');
            if ($quantity < 0 && $free <= $limit && $free - $quantity > $limit) {
                Outbox::emit('inventory.low_stock', $sku, ['sku_id' => $sku->id, 'sku' => $sku->code, 'available' => $free]);
            }

            return $v->refresh();
        });
    }

    /** Holds stock for an order. SKUs that were never counted are left alone, so sellers without inventory are not blocked. */
    public static function reserve(Order $o): void
    {
        if (! $o->warehouse_id || $o->store_shipment || in_array($o->status, ['cancelled'], true)) {
            return;
        }
        foreach ($o->orderItems()->whereNotNull('sku_id')->get() as $i) {
            $held = (int) InventoryReservation::where('order_item_id', $i->id)->whereIn('status', ['held', 'picked', 'consumed'])->sum('quantity');
            $need = $i->quantity - $i->cancelled_quantity - $held;
            foreach ($need > 0 ? InventoryLevel::where('sku_id', $i->sku_id)->where('warehouse_id', $o->warehouse_id)->whereIn('location_id', Location::where('is_pickable', true)->select('id'))
                ->whereRaw('on_hand > reserved')->orderBy('id')->lockForUpdate()->get() : [] as $v) {
                $n = min($need, $v->on_hand - $v->reserved);
                InventoryReservation::create(['order_item_id' => $i->id, 'inventory_level_id' => $v->id, 'quantity' => $n]);
                $v->update(['reserved' => $v->reserved + $n]);
                if (($need -= $n) <= 0) {
                    break;
                }
            }
        }
    }

    public static function release(Order $o): void
    {
        foreach (InventoryReservation::whereIn('order_item_id', $o->orderItems()->select('id'))->whereIn('status', ['held', 'picked'])->lockForUpdate()->get() as $r) {
            InventoryLevel::where('id', $r->inventory_level_id)->update(['reserved' => DB::raw('reserved - '.(int) $r->quantity)]);
            $r->update(['status' => 'released']);
        }
    }

    /** Takes the held pieces out of stock when a parcel leaves. */
    public static function consume(string $orderItemId, int $quantity, string $shipmentId): void
    {
        foreach (InventoryReservation::where('order_item_id', $orderItemId)->whereIn('status', ['held', 'picked'])->orderBy('created_at')->lockForUpdate()->get() as $r) {
            if ($quantity <= 0) {
                return;
            }
            $n = min($quantity, $r->quantity);
            $v = InventoryLevel::where('id', $r->inventory_level_id)->lockForUpdate()->firstOrFail();
            $v->update(['reserved' => $v->reserved - $n]);
            if ($n < $r->quantity) {
                InventoryReservation::create(['order_item_id' => $orderItemId, 'inventory_level_id' => $v->id, 'quantity' => $r->quantity - $n, 'status' => $r->status]);
            }
            $r->update(['quantity' => $n, 'status' => 'consumed']);
            self::move(Sku::findOrFail($v->sku_id), Location::findOrFail($v->location_id), -$n, 'sale', 'shipments', $shipmentId);
            $quantity -= $n;
        }
    }

    public static function warehouseLocation(string $warehouseId, ?string $locationId): Location
    {
        Warehouse::findOrFail($warehouseId);

        return $locationId ? Location::where('warehouse_id', $warehouseId)->findOrFail($locationId) : self::defaultLocation($warehouseId);
    }
}
