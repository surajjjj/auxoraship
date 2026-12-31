<?php

namespace App\Modules\Returns;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Refund;
use App\Models\ReturnInspection;
use App\Models\ReturnItem;
use App\Models\ReturnRequest;
use App\Models\RtoRecord;
use App\Models\SalesChannel;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\Sku;
use App\Modules\Events\Outbox;
use App\Modules\Finance\Ledger;
use App\Modules\Inventory\Stock;
use App\Modules\Orders\OrderIngestor;
use App\Modules\Orders\OrderView;
use App\Modules\Shipments\BookingService;
use App\Modules\Shipments\ShipmentService;
use App\Modules\Shipments\ShipmentView;
use App\Support\Audit;
use App\Support\Problem;
use App\Support\Sequence;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

final class ReturnService
{
    public const REASONS = ['size_or_fit' => 'Size or fit', 'damaged' => 'Damaged', 'wrong_item' => 'Wrong item', 'not_as_described' => 'Not as described', 'quality' => 'Quality', 'changed_mind' => 'Changed mind', 'late' => 'Came too late', 'other' => 'Other'];

    public static function create(Order $o, array $d, string $by = 'seller'): ReturnRequest
    {
        return DB::transaction(function () use ($o, $d, $by) {
            Order::where('id', $o->id)->lockForUpdate()->first();
            $done = Shipment::where('order_id', $o->id)->where('direction', 'forward')->where('status', 'delivered')->pluck('id');
            if ($done->isEmpty()) {
                throw Problem::conflict('not_delivered', 'A return can start only after delivery.');
            }
            $r = ReturnRequest::create(['order_id' => $o->id, 'number' => Sequence::number('RET'), 'type' => $d['type'], 'requested_by' => $by]);
            foreach ($d['items'] as $k => $i) {
                $item = OrderItem::where('order_id', $o->id)->find($i['order_item_id']) ?? throw Problem::invalid("items.$k.order_item_id", 'This item is not part of the order.');
                $delivered = (int) ShipmentItem::whereIn('shipment_id', $done)->where('order_item_id', $item->id)->sum('quantity');
                $asked = (int) ReturnItem::where('order_item_id', $item->id)->whereIn('return_id', ReturnRequest::where('order_id', $o->id)->where('status', '!=', 'rejected')->select('id'))->sum('quantity');
                if ($i['quantity'] > $delivered - $asked) {
                    throw Problem::invalid("items.$k.quantity", 'Only '.max(0, $delivered - $asked).' delivered pieces can still be returned.');
                }
                ReturnItem::create(['return_id' => $r->id, 'order_item_id' => $item->id, 'quantity' => $i['quantity'], 'reason_code' => $i['reason_code'], 'reason_text' => $i['reason_text'] ?? null]);
            }
            Outbox::emit('return.requested', $r, self::event($r));

            return $r;
        });
    }

    public static function event(ReturnRequest $r): array
    {
        return $r->only('number', 'order_id', 'type', 'status', 'refund_status') + ['return_id' => $r->id];
    }

    /** Approves, and books the pickup if a connected courier takes returns. */
    public static function approve(ReturnRequest $r, bool $book = true, ?string $serviceId = null, ?string $reason = null): ReturnRequest
    {
        if (! in_array($r->status, ['requested', 'approved'], true) || $r->reverse_shipment_id) {
            throw Problem::conflict('cannot_approve', 'This return is already past approval.');
        }
        $s = DB::transaction(function () use ($r, $book) {
            if ($r->status === 'requested') {
                $r->update(['status' => 'approved']);
                Audit::log('return.approved', $r);
                Outbox::emit('return.approved', $r, self::event($r));
            }
            if (! $book) {
                return null;
            }
            $o = $r->order;
            $first = Shipment::where('order_id', $o->id)->where('direction', 'forward')->where('status', 'delivered')->orderByDesc('delivered_at')->firstOrFail();
            $items = $r->returnItems()->with('orderItem.sku')->get();
            $value = $items->sum(fn ($i) => intdiv($i->orderItem->total_minor * $i->quantity, $i->orderItem->quantity));
            $s = Shipment::create(['order_id' => $o->id, 'warehouse_id' => $first->warehouse_id, 'number' => Sequence::number('SHP'), 'direction' => 'reverse', 'payment_method' => 'prepaid', 'declared_value_minor' => $value, 'currency' => $o->currency]);
            $box = $first->packages()->orderBy('sequence')->first()->only('length_mm', 'width_mm', 'height_mm');
            $weight = $items->sum(fn ($i) => ($i->orderItem->sku?->weight_g ?? 0) * $i->quantity) ?: Settings::get('default_package.weight_g');
            ShipmentService::boxes($s, [$box + ['weight_g' => $weight, 'items' => $items->map(fn ($i) => ['order_item_id' => $i->order_item_id, 'quantity' => $i->quantity])->all()]]);
            $r->update(['reverse_shipment_id' => $s->id]);

            return $s;
        });
        if ($s) {
            try {
                BookingService::start($s, null, $serviceId, $reason);
                $r->update(['status' => 'pickup_booked']);
            } catch (Problem $e) {
                ShipmentService::dropDraft($s);
                $r->update(['reverse_shipment_id' => null]);
                throw new Problem(409, 'pickup_not_booked', 'The return is approved, but no pickup was booked: '.$e->getMessage());
            }
        }

        return $r->refresh();
    }

    public static function reject(ReturnRequest $r, string $reason): void
    {
        if ($r->status !== 'requested') {
            throw Problem::conflict('cannot_reject', 'Only a new request can be rejected.');
        }
        $r->update(['status' => 'rejected']);
        Audit::log('return.rejected', $r, null, ['reason' => $reason]);
    }

    /** The buyer sent it back another way, or the courier did not report it. */
    public static function receive(ReturnRequest $r): void
    {
        if (! in_array($r->status, ['approved', 'pickup_booked', 'in_transit'], true)) {
            throw Problem::conflict('cannot_receive', 'This return cannot be received now.');
        }
        $r->update(['status' => 'received']);
        Audit::log('return.received', $r);
        Outbox::emit('return.received', $r, self::event($r));
    }

    public static function inspect(ReturnRequest $r, array $d, ?string $userId): ReturnRequest
    {
        return DB::transaction(function () use ($r, $d, $userId) {
            $r = ReturnRequest::where('id', $r->id)->lockForUpdate()->first();
            if ($r->status !== 'received') {
                throw Problem::conflict('not_received', 'Mark the return as received before you check it.');
            }
            $i = ReturnItem::where('return_id', $r->id)->findOrFail($d['return_item_id']);
            $done = (int) ReturnInspection::where('return_item_id', $i->id)->sum('quantity');
            if ($d['quantity'] > $i->quantity - $done) {
                throw Problem::invalid('quantity', 'Only '.($i->quantity - $done).' pieces are left to check.');
            }
            if ($d['disposition'] === 'restock' && $d['result'] === 'fail') {
                throw Problem::invalid('disposition', 'A failed item cannot go back into stock.');
            }
            ReturnInspection::create(['return_item_id' => $i->id, 'result' => $d['result'], 'disposition' => $d['disposition'], 'quantity' => $d['quantity'], 'photos' => $d['photo_keys'] ?? [], 'notes' => $d['notes'] ?? null, 'inspected_by' => $userId]);
            $item = $i->orderItem;
            $item->update(['returned_quantity' => min($item->fulfilled_quantity, $item->returned_quantity + $d['quantity'])]);
            $wh = Shipment::where('order_id', $r->order_id)->where('direction', 'forward')->where('status', 'delivered')->value('warehouse_id') ?? $r->order->warehouse_id;
            if ($item->sku_id && $wh && in_array($d['disposition'], ['restock', 'repair', 'scrap'], true)) {
                $l = $d['disposition'] === 'restock' ? Stock::defaultLocation($wh) : Stock::quarantine($wh);
                Stock::move(Sku::findOrFail($item->sku_id), $l, $d['quantity'], 'return', 'returns', $r->id);
                if ($d['disposition'] === 'scrap') {
                    Stock::move(Sku::findOrFail($item->sku_id), $l, $d['quantity'], 'damage', 'returns', $r->id);
                }
            }
            $total = (int) $r->returnItems()->sum('quantity');
            $checked = (int) ReturnInspection::whereIn('return_item_id', $r->returnItems()->select('id'))->sum('quantity');
            if ($checked >= $total) {
                $r->update(['status' => 'inspected', 'refund_status' => $r->type === 'return' ? 'pending' : 'none']);
                Outbox::emit('return.inspected', $r, self::event($r));
                if ($r->type === 'exchange') {
                    self::exchange($r);
                }
            }

            return $r->refresh();
        });
    }

    /** Makes the replacement order. It costs nothing and is shipped like any other order. */
    private static function exchange(ReturnRequest $r): void
    {
        $o = $r->order()->with('orderAddresses', 'orderItems')->first();
        $a = OrderView::address($o->orderAddresses->firstWhere('type', 'shipping'));
        $new = OrderIngestor::ingest(SalesChannel::where('type', 'manual')->firstOrFail(), ['external_order_id' => $r->number, 'order_number' => $o->order_number.'-EX', 'placed_at' => now(), 'currency' => $o->currency, 'payment_method' => 'prepaid', 'total_minor' => 0, 'warehouse_id' => $o->warehouse_id, 'tags' => ['exchange'],
            'shipping_address' => $a + ['email' => $o->customer?->email], 'items' => $r->returnItems()->with('orderItem.sku')->get()->map(fn ($i) => ['external_item_id' => $i->id, 'sku' => $i->orderItem->sku?->code, 'name' => $i->orderItem->name, 'quantity' => $i->quantity, 'unit_price_minor' => 0])->all()], 'exchange')['order'];
        $r->update(['exchange_order_id' => $new->id, 'status' => 'closed']);
    }

    public static function refund(Order $o, array $d): Refund
    {
        return DB::transaction(function () use ($o, $d) {
            Order::where('id', $o->id)->lockForUpdate()->first();
            $before = (int) Refund::where('order_id', $o->id)->where('status', '!=', 'failed')->sum('amount_minor');
            if ($d['amount_minor'] > $o->total_minor - $before) {
                throw Problem::invalid('amount_minor', 'The refunds would be more than the order total.');
            }
            $r = Refund::create(['order_id' => $o->id, 'return_id' => $d['return_id'] ?? null, 'amount_minor' => $d['amount_minor'], 'currency' => $o->currency, 'method' => $d['method']]);
            Audit::log('refund.created', $r, null, ['amount_minor' => $r->amount_minor]);

            return $r;
        });
    }

    /** Auxoraship does not move money. A person confirms that the refund was paid. */
    public static function refundPaid(Refund $f, bool $paid, ?string $reference): Refund
    {
        return DB::transaction(function () use ($f, $paid, $reference) {
            $f = Refund::where('id', $f->id)->lockForUpdate()->first();
            if ($f->status !== 'pending') {
                throw Problem::conflict('refund_closed', 'This refund is already closed.');
            }
            $j = $paid ? Ledger::post("refund:{$f->id}", 'refund', ['5300' => $f->amount_minor, '1200' => -$f->amount_minor], 'refunds', $f->id, $f->currency) : null;
            $f->update(['status' => $paid ? 'processed' : 'failed', 'external_reference' => $reference, 'journal_id' => $j?->id]);
            if ($f->return_id) {
                ReturnRequest::where('id', $f->return_id)->update(['refund_status' => $paid ? 'processed' : 'failed'] + ($paid ? ['status' => 'closed'] : []));
            }
            Audit::log('refund.'.$f->status, $f, null, ['reference' => $reference]);
            if ($paid) {
                Outbox::emit('refund.processed', $f, ['refund_id' => $f->id, 'order_id' => $f->order_id, 'amount_minor' => $f->amount_minor, 'currency' => $f->currency]);
            }

            return $f;
        });
    }

    public static function receiveRto(RtoRecord $r, string $result): RtoRecord
    {
        return DB::transaction(function () use ($r, $result) {
            $r = RtoRecord::where('id', $r->id)->lockForUpdate()->first();
            if ($r->stock_result) {
                throw Problem::conflict('already_received', 'This parcel was already checked in.');
            }
            $s = Shipment::findOrFail($r->shipment_id);
            $r->update(['stock_result' => $result]);
            if (! $s->is_test && $result !== 'missing') {
                foreach ($s->shipmentItems()->with('orderItem')->get() as $i) {
                    if ($i->orderItem->sku_id) {
                        $sku = Sku::findOrFail($i->orderItem->sku_id);
                        $l = $result === 'restocked' ? Stock::defaultLocation($s->warehouse_id) : Stock::quarantine($s->warehouse_id);
                        Stock::move($sku, $l, $i->quantity, 'return', 'rto_records', $r->id);
                        if ($result === 'damaged') {
                            Stock::move($sku, $l, $i->quantity, 'damage', 'rto_records', $r->id);
                        }
                    }
                }
            }
            Audit::log('rto.checked_in', $r, null, ['result' => $result]);

            return $r;
        });
    }

    public static function present(ReturnRequest $r, bool $full = false): array
    {
        $out = $r->only('id', 'number', 'order_id', 'type', 'status', 'refund_status', 'requested_by', 'reverse_shipment_id', 'exchange_order_id', 'created_at') + ['order_number' => $r->order->order_number, 'buyer' => $r->order->orderAddresses->firstWhere('type', 'shipping')?->name,
            'items' => $r->returnItems->map(fn ($i) => $i->only('id', 'order_item_id', 'quantity', 'reason_code', 'reason_text') + ['name' => $i->orderItem->name, 'inspected' => (int) $i->returnInspections->sum('quantity'), 'inspections' => $i->returnInspections->map(fn ($x) => $x->only('result', 'disposition', 'quantity', 'notes'))])];
        if ($full) {
            $s = $r->reverse_shipment_id ? Shipment::find($r->reverse_shipment_id) : null;
            $out += ['shipment' => $s ? ShipmentView::brief($s) : null, 'refunds' => Refund::where('return_id', $r->id)->get(['id', 'amount_minor', 'currency', 'status', 'method', 'external_reference']),
                'suggested_refund_minor' => $r->returnItems->sum(fn ($i) => intdiv($i->orderItem->total_minor * $i->quantity, $i->orderItem->quantity))];
        }

        return $out;
    }
}
