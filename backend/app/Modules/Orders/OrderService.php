<?php

namespace App\Modules\Orders;

use App\Models\Order;
use App\Models\Shipment;
use App\Models\Warehouse;
use App\Modules\Events\Outbox;
use App\Modules\Inventory\Stock;
use App\Modules\Shipments\ShipmentService;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Problem;
use Illuminate\Support\Facades\DB;

final class OrderService
{
    /** Works out the status from the facts. A hold or a cancellation set by a person is never undone here. */
    public static function settle(Order $o): void
    {
        $o->refresh();
        if (in_array($o->status, ['on_hold', 'cancelled'], true)) {
            return;
        }
        if ($o->store_shipment) {
            $state = $o->store_shipment['state'];
            $o->update(['status' => in_array($state, ['delivered', 'returned'], true) ? 'completed' : 'processing', 'fulfillment_status' => ['waiting' => 'unfulfilled', 'returned' => 'returned'][$state] ?? 'fulfilled']);

            return;
        }
        $items = $o->orderItems()->get();
        $open = $items->sum(fn ($i) => $i->quantity - $i->cancelled_quantity - $i->fulfilled_quantity);
        $sent = $items->sum('fulfilled_quantity');
        $active = $o->shipments()->where('direction', '!=', 'reverse')->whereNotIn('status', ['cancelled', 'booking_failed'])->get(['status']);
        $address = $o->orderAddresses()->where('type', 'shipping')->first();
        $status = match (true) {
            $active->isNotEmpty() && $open <= 0 && $active->every(fn ($s) => in_array($s->status, ['delivered', 'rto_delivered', 'lost'], true)) => 'completed',
            $active->isNotEmpty() => 'processing',
            $address && $address->quality !== 'invalid' && $o->warehouse_id !== null => 'ready',
            default => 'new',
        };
        $allBack = $active->isNotEmpty() && $active->every(fn ($s) => $s->status === 'rto_delivered');
        $o->update(['status' => $status, 'fulfillment_status' => $sent === 0 ? 'unfulfilled' : ($allBack && $open <= 0 ? 'returned' : ($open > 0 ? 'partial' : 'fulfilled'))]);
    }

    public static function hold(Order $o, string $reason, string $source = 'panel'): void
    {
        if (! in_array($o->status, ['new', 'ready'], true)) {
            throw Problem::conflict('cannot_hold', 'Only orders without a shipment can be put on hold.');
        }
        DB::transaction(function () use ($o, $reason, $source) {
            $from = $o->status;
            $o->update(['status' => 'on_hold']);
            OrderIngestor::event($o, 'held', $from, 'on_hold', $source, ['reason' => $reason]);
            Outbox::emit('order.held', $o, OrderView::event($o) + ['reason' => $reason]);
        });
    }

    public static function release(Order $o, string $source = 'panel'): void
    {
        if ($o->status !== 'on_hold') {
            throw Problem::conflict('not_on_hold', 'This order is not on hold.');
        }
        DB::transaction(function () use ($o, $source) {
            CodConfirm::close($o);
            $o->update(['status' => 'new']);
            self::settle($o);
            OrderIngestor::event($o, 'released', 'on_hold', $o->status, $source);
            Outbox::emit('order.updated', $o, OrderView::event($o));
        });
    }

    public static function cancel(Order $o, string $reason, string $source = 'panel'): void
    {
        if ($o->status === 'cancelled') {
            return;
        }
        $live = Shipment::where('order_id', $o->id)->whereNotIn('status', ['draft', 'booking_failed', 'cancelled'])->pluck('number');
        if ($live->isNotEmpty()) {
            throw Problem::conflict('has_shipments', 'Cancel the shipment first: '.$live->implode(', ').'.');
        }
        DB::transaction(function () use ($o, $reason, $source) {
            foreach (Shipment::where('order_id', $o->id)->whereIn('status', ['draft', 'booking_failed'])->get() as $s) {
                ShipmentService::dropDraft($s);
            }
            CodConfirm::close($o);
            Stock::release($o);
            $from = $o->status;
            $o->update(['status' => 'cancelled', 'cancelled_at' => now()]);
            OrderIngestor::event($o, 'cancelled', $from, 'cancelled', $source, ['reason' => $reason]);
            Outbox::emit('order.cancelled', $o, OrderView::event($o) + ['reason' => $reason]);
            if (Actor::current()->type !== 'system') {
                Audit::log('order.cancelled', $o, ['status' => $from], ['status' => 'cancelled', 'reason' => $reason]);
            }
        });
    }

    public static function update(Order $o, array $d): void
    {
        if (in_array($o->status, ['cancelled', 'completed'], true)) {
            throw Problem::conflict('order_closed', 'This order is closed and can no longer be changed.');
        }
        $booked = Shipment::where('order_id', $o->id)->whereNotIn('status', ['draft', 'booking_failed', 'cancelled'])->exists();
        if ($booked && array_intersect_key($d, array_flip(['shipping_address', 'warehouse_id', 'cod_amount_minor', 'package']))) {
            throw Problem::conflict('already_booked', 'A courier is already booked with the old details. Cancel the shipment first, or use an NDR action to change the address.');
        }
        DB::transaction(function () use ($o, $d) {
            $before = $o->only(array_keys(array_diff_key($d, ['shipping_address' => 1])));
            if (isset($d['cod_amount_minor'])) {
                $cod = (int) $d['cod_amount_minor'];
                if ($cod > $o->total_minor) {
                    throw Problem::invalid('cod_amount_minor', 'The COD amount cannot be more than the order total.');
                }
                $d['payment_method'] = $cod === 0 ? 'prepaid' : ($cod < $o->total_minor ? 'partial_cod' : 'cod');
            }
            $moved = isset($d['warehouse_id']) && $d['warehouse_id'] !== $o->warehouse_id;
            if ($moved) {
                Warehouse::where('is_active', true)->findOrFail($d['warehouse_id']);
                Stock::release($o);
            }
            if (isset($d['shipping_address'])) {
                $old = $o->orderAddresses()->where('type', 'shipping')->first();
                $new = array_replace(OrderView::address($old) ?? ['country' => 'IN', 'name' => '-', 'line1' => '-'], $d['shipping_address']);
                OrderIngestor::address($o, 'shipping', $new);
                // The audit log records that the address changed, not the buyer's old address.
                Audit::log('order.address_changed', $o, null, ['fields' => array_keys($d['shipping_address'])]);
            }
            $o->update(array_diff_key($d, ['shipping_address' => 1]));
            if (! empty($d['package'])) { // A draft that waits for a courier gets the new size too.
                foreach (Shipment::where('order_id', $o->id)->whereIn('status', ['draft', 'booking_failed'])->withCount('packages')->get()->where('packages_count', 1) as $s) {
                    $s->packages()->update($d['package']);
                }
            }
            if ($before) {
                Audit::log('order.updated', $o, $before, $o->only(array_keys($before)));
            }
            self::settle($o);
            if ($moved) {
                Stock::reserve($o);
            }
            OrderIngestor::event($o, 'edited', null, null, Actor::current()->type, ['fields' => array_keys($d)]);
            Outbox::emit('order.updated', $o, OrderView::event($o));
        });
    }
}
