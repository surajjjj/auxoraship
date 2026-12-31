<?php

namespace App\Modules\Shipments;

use App\Models\Order;
use App\Models\Package;
use App\Models\Shipment;
use App\Models\ShipmentException;
use App\Models\ShipmentItem;
use App\Models\Warehouse;
use App\Modules\Events\Outbox;
use App\Modules\Inventory\Stock;
use App\Modules\Orders\OrderService;
use App\Support\Problem;
use App\Support\Sequence;
use App\Support\Settings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ShipmentService
{
    /** Quantity of each order item that is not in any shipment yet. */
    public static function left(Order $o): Collection
    {
        $used = ShipmentItem::whereIn('shipment_id', Shipment::where('order_id', $o->id)->where('direction', '!=', 'reverse')->where('status', '!=', 'cancelled')->select('id'))->groupBy('order_item_id')->selectRaw('order_item_id, sum(quantity) as n')->pluck('n', 'order_item_id');

        return $o->orderItems()->with('sku')->get()->mapWithKeys(fn ($i) => [$i->id => max(0, $i->quantity - $i->cancelled_quantity - (int) ($used[$i->id] ?? 0))]);
    }

    /** One box with everything that is left, sized from the SKUs or the company default. */
    public static function defaultPackages(Order $o): array
    {
        $left = self::left($o);
        $items = $o->orderItems()->with('sku')->get()->filter(fn ($i) => $left[$i->id] > 0);
        $whole = $o->orderItems()->get()->every(fn ($i) => $left[$i->id] >= $i->quantity - $i->cancelled_quantity);

        return [array_diff_key(self::box($whole ? $o->package : null, $items, $left->all()), ['from' => 1]) + [
            'items' => $items->map(fn ($i) => ['order_item_id' => $i->id, 'quantity' => $left[$i->id]])->values()->all()]];
    }

    /**
     * Weight and size of one box: what a person set, else what the products say, else the company default.
     * "from" says which of these it was, so that a guess never looks like a measured box.
     *
     * @param  array<string, int>  $n  pieces of each order item
     */
    public static function box(?array $set, Collection $items, array $n): array
    {
        if ($set) {
            return $set + ['from' => 'set'];
        }
        $d = Settings::get('default_package');
        $weight = $items->every(fn ($i) => $i->sku?->weight_g) ? $items->sum(fn ($i) => $i->sku->weight_g * $n[$i->id]) : 0;
        $one = $items->count() === 1 && $n[$items->first()->id] === 1 ? $items->first()->sku : null;

        return ['weight_g' => $weight ?: $d['weight_g'], 'length_mm' => $one?->length_mm ?: $d['length_mm'], 'width_mm' => $one?->width_mm ?: $d['width_mm'], 'height_mm' => $one?->height_mm ?: $d['height_mm'],
            'from' => ! $weight ? 'default' : ($one?->length_mm ? 'products' : 'weight')];
    }

    public static function create(Order $o, array $d): Shipment
    {
        if ($o->store_shipment) {
            StoreHandover::take($o);
        }

        return DB::transaction(function () use ($o, $d) {
            $o = Order::where('id', $o->id)->lockForUpdate()->firstOrFail();
            if ($o->store_shipment) {
                throw Problem::conflict('shipped_by_store', 'The store ships this order itself'.(empty($o->store_shipment['by']) ? '' : " through {$o->store_shipment['by']}").'. A second courier is not booked here.');
            }
            if (! in_array($o->status, ['ready', 'processing'], true)) {
                throw Problem::conflict('order_not_ready', match ($o->status) {
                    'on_hold' => 'This order is on hold. Release it first.', 'cancelled' => 'This order is cancelled.', 'completed' => 'This order is already complete.', default => 'Fix the address or choose a warehouse first.'
                });
            }
            $w = Warehouse::where('is_active', true)->findOrFail($d['warehouse_id'] ?? $o->warehouse_id);
            $packages = $d['packages'] ?? self::defaultPackages($o);
            $left = self::left($o);
            $take = [];
            foreach ($packages as $k => $p) {
                foreach ($p['items'] ?? [] as $i) {
                    if (! isset($left[$i['order_item_id']])) {
                        throw Problem::invalid("packages.$k.items", 'This item is not part of the order.');
                    }
                    $take[$i['order_item_id']] = ($take[$i['order_item_id']] ?? 0) + $i['quantity'];
                }
            }
            if (! $take) { // No split given: everything goes into the first box.
                $packages[0]['items'] = $left->filter()->map(fn ($n, $id) => ['order_item_id' => $id, 'quantity' => $n])->values()->all();
                $take = $left->filter()->all();
            }
            if (! $take) {
                throw Problem::conflict('nothing_left', 'Everything in this order is already in a shipment.');
            }
            foreach ($take as $id => $n) {
                if ($n > $left[$id]) {
                    throw Problem::conflict('too_many', "Only {$left[$id]} pieces of this item are left to ship.");
                }
            }
            $items = $o->orderItems()->get()->keyBy('id');
            $value = 0;
            foreach ($take as $id => $n) {
                $value += intdiv($items[$id]->total_minor * $n, $items[$id]->quantity);
            }
            $last = $left->every(fn ($n, $id) => $n === ($take[$id] ?? 0));
            $others = Shipment::where('order_id', $o->id)->where('direction', 'forward')->where('status', '!=', 'cancelled');
            $codLeft = $o->cod_amount_minor - (int) (clone $others)->sum('cod_amount_minor');
            // The last parcel carries what is left of the COD amount, so the parts always add up.
            $cod = $last ? $codLeft : min($codLeft, $o->total_minor ? (int) round($o->cod_amount_minor * $value / max(1, $items->sum('total_minor'))) : 0);
            $s = Shipment::create(['order_id' => $o->id, 'warehouse_id' => $w->id, 'number' => Sequence::number('SHP'), 'direction' => 'forward', 'payment_method' => $cod > 0 ? 'cod' : 'prepaid', 'cod_amount_minor' => $cod,
                'declared_value_minor' => $last && ! $others->exists() ? $o->total_minor : $value, 'currency' => $o->currency, 'eway_bill_number' => $d['eway_bill_number'] ?? null]);
            self::boxes($s, $packages);
            OrderService::settle($o);
            Outbox::emit('shipment.created', $s, ShipmentView::event($s));

            return $s->refresh();
        });
    }

    public static function boxes(Shipment $s, array $packages): void
    {
        foreach (array_values($packages) as $n => $p) {
            $box = Package::create(['shipment_id' => $s->id, 'sequence' => $n + 1, 'weight_g' => $p['weight_g'], 'length_mm' => $p['length_mm'], 'width_mm' => $p['width_mm'], 'height_mm' => $p['height_mm'], 'barcode' => $s->number.'-'.($n + 1)]);
            foreach (collect($p['items'] ?? [])->groupBy('order_item_id') as $id => $rows) {
                ShipmentItem::create(['shipment_id' => $s->id, 'order_item_id' => $id, 'package_id' => $box->id, 'quantity' => $rows->sum('quantity')]);
            }
        }
    }

    public static function dropDraft(Shipment $s): void
    {
        $s->update(['status' => 'cancelled']);
        Outbox::emit('shipment.cancelled', $s, ShipmentView::event($s));
    }

    /** Adds or takes back the shipped quantity on the order lines. */
    public static function countFulfilled(Shipment $s, int $sign): void
    {
        if ($s->direction === 'reverse') {
            return;
        }
        foreach ($s->shipmentItems()->get()->groupBy('order_item_id') as $id => $rows) {
            DB::table('order_items')->where('id', $id)->update(['fulfilled_quantity' => DB::raw('fulfilled_quantity + '.($sign * (int) $rows->sum('quantity')))]);
        }
        OrderService::settle($s->order);
    }

    /** The parcel has left the building: stock goes down once. */
    public static function dispatched(Shipment $s): void
    {
        DB::transaction(function () use ($s) {
            $boxes = Package::where('shipment_id', $s->id)->whereNull('dispatched_at')->lockForUpdate()->get();
            foreach ($boxes as $b) {
                $b->update(['dispatched_at' => now()]);
                if (! $s->is_test && $s->direction !== 'reverse') {
                    foreach (ShipmentItem::where('package_id', $b->id)->get() as $i) {
                        Stock::consume($i->order_item_id, $i->quantity, $s->id);
                    }
                }
            }
        });
    }

    public static function exception(Shipment $s, string $type, string $detail): ShipmentException
    {
        $open = ShipmentException::where('shipment_id', $s->id)->where('type', $type)->where('status', '!=', 'resolved')->first();
        if ($open) {
            return $open;
        }
        $x = ShipmentException::create(['shipment_id' => $s->id, 'type' => $type, 'detail' => $detail]);
        Outbox::emit('shipment.exception_opened', $s, ShipmentView::event($s) + ['exception_type' => $type, 'detail' => $detail]);

        return $x;
    }

    public static function resolveExceptions(Shipment $s, array $types): void
    {
        ShipmentException::where('shipment_id', $s->id)->whereIn('type', $types)->where('status', '!=', 'resolved')->update(['status' => 'resolved', 'resolved_at' => now()]);
    }
}
