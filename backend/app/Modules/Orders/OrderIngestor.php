<?php

namespace App\Modules\Orders;

use App\Models\ChannelListing;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderAddress;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Models\OrderSyncEvent;
use App\Models\SalesChannel;
use App\Models\Shipment;
use App\Models\Sku;
use App\Modules\Events\Outbox;
use App\Modules\Inventory\Stock;
use App\Support\Phone;
use App\Support\Problem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The one door for orders from every store, file and API. The same order can arrive many times and is stored once. */
final class OrderIngestor
{
    public const GSTIN = '/^\d{2}[A-Z]{5}\d{4}[A-Z][A-Z\d]Z[A-Z\d]$/';

    public const RULES = [
        'external_order_id' => 'required|string|max:190', 'order_number' => 'nullable|string|max:100', 'placed_at' => 'required|date', 'currency' => 'required|string|size:3',
        'payment_method' => 'required|in:prepaid,cod,partial_cod', 'payment_status' => 'nullable|in:pending,paid,partially_paid,refunded',
        'subtotal_minor' => 'nullable|integer|min:0', 'discount_minor' => 'nullable|integer|min:0', 'shipping_minor' => 'nullable|integer|min:0', 'tax_minor' => 'nullable|integer|min:0',
        'total_minor' => 'required|integer|min:0|max:100000000000', 'cod_amount_minor' => 'nullable|integer|min:0', 'warehouse_id' => 'nullable|uuid', 'tags' => 'nullable|array|max:50', 'tags.*' => 'string|max:60', 'notes' => 'nullable|string|max:2000', 'customs' => 'nullable|array:purpose,terms,description', 'customs.purpose' => 'nullable|in:sale,gift,sample,return,repair', 'customs.terms' => 'nullable|in:DAP,DDP', 'customs.description' => 'nullable|string|max:100', 'buyer_gstin' => ['nullable', 'string', 'regex:'.self::GSTIN],
        'shipping_address' => 'required|array', 'shipping_address.name' => 'required|string|max:200', 'shipping_address.phone' => 'nullable|string|max:30', 'shipping_address.email' => 'nullable|string|max:190', 'shipping_address.line1' => 'required|string|max:500', 'shipping_address.line2' => 'nullable|string|max:500',
        'shipping_address.landmark' => 'nullable|string|max:200', 'shipping_address.city' => 'nullable|string|max:120', 'shipping_address.state' => 'nullable|string|max:120', 'shipping_address.postal_code' => 'nullable|string|max:20', 'shipping_address.country' => 'required|string|size:2',
        // Only for stores that ship the order themselves. It then shows here, and no courier can be booked for it.
        'store_shipment' => 'nullable|array:state,by,courier,awb,url,note', 'store_shipment.state' => 'required_with:store_shipment|in:waiting,shipped,out,delivered,returning,returned', 'store_shipment.by' => 'nullable|string|max:60', 'store_shipment.courier' => 'nullable|string|max:120',
        'store_shipment.awb' => 'nullable|string|max:100', 'store_shipment.url' => 'nullable|url:https|max:500', 'store_shipment.note' => 'nullable|string|max:300',
        'billing_address' => 'nullable|array', 'billing_address.name' => 'required_with:billing_address|string|max:200', 'billing_address.line1' => 'required_with:billing_address|string|max:500', 'billing_address.country' => 'required_with:billing_address|string|size:2',
        'items' => 'required|array|min:1|max:500', 'items.*.external_item_id' => 'required|string|max:190|distinct', 'items.*.sku' => 'nullable|string|max:190', 'items.*.name' => 'required|string|max:500', 'items.*.quantity' => 'required|integer|min:1|max:100000',
        'items.*.unit_price_minor' => 'required|integer|min:0', 'items.*.discount_minor' => 'nullable|integer|min:0', 'items.*.tax_minor' => 'nullable|integer|min:0', 'items.*.total_minor' => 'nullable|integer|min:0', 'items.*.hsn_code' => 'nullable|string|max:20',
    ];

    /** @return array{order: Order, result: string} result: created, updated, unchanged, stale */
    public static function ingest(SalesChannel $channel, array $o, string $source): array
    {
        $o['placed_at'] = CarbonImmutable::parse($o['placed_at'])->utc();
        $o['source_updated_at'] = empty($o['source_updated_at']) ? null : CarbonImmutable::parse($o['source_updated_at'])->utc();
        $total = (int) $o['total_minor'];
        $cod = match ($o['payment_method']) {
            'prepaid' => 0, 'cod' => (int) ($o['cod_amount_minor'] ?? 0) ?: $total, default => (int) ($o['cod_amount_minor'] ?? 0)
        };
        if ($cod > $total || ($o['payment_method'] === 'partial_cod' && $cod === 0)) {
            throw Problem::invalid('cod_amount_minor', 'The COD amount must be more than zero and not more than the order total.');
        }

        return DB::transaction(function () use ($channel, $o, $source, $total, $cod) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 2))', [$channel->id.$o['external_order_id']]);
            $order = Order::where('sales_channel_id', $channel->id)->where('external_order_id', $o['external_order_id'])->lockForUpdate()->first();
            if ($order && $o['source_updated_at'] && $order->source_updated_at?->gt($o['source_updated_at'])) {
                self::log($order, 'read', 'skipped', $o, 'An older version arrived late.');

                return ['order' => $order, 'result' => 'stale'];
            }
            if ($order && ! empty($o['source_version']) && $order->source_version === $o['source_version']) {
                return ['order' => $order, 'result' => 'unchanged'];
            }
            $customer = self::customer($o['shipping_address'], ! $order);
            $money = ['payment_method' => $o['payment_method'], 'payment_status' => $o['payment_status'] ?? ($o['payment_method'] === 'prepaid' ? 'paid' : 'pending'), 'subtotal_minor' => (int) ($o['subtotal_minor'] ?? $total), 'discount_minor' => (int) ($o['discount_minor'] ?? 0),
                'shipping_minor' => (int) ($o['shipping_minor'] ?? 0), 'tax_minor' => (int) ($o['tax_minor'] ?? 0), 'total_minor' => $total, 'cod_amount_minor' => $cod, 'source_updated_at' => $o['source_updated_at'], 'source_version' => $o['source_version'] ?? null, 'store_shipment' => $o['store_shipment'] ?? null];

            // Taken over a moment ago: a page that the store wrote before that must not give it back.
            if ($order && ! $order->store_shipment && Shipment::where('order_id', $order->id)->whereNotIn('status', ['cancelled'])->exists()) {
                $money['store_shipment'] = null;
            }
            if (! $order) {
                $order = Order::create($money + ['sales_channel_id' => $channel->id, 'customer_id' => $customer?->id, 'external_order_id' => $o['external_order_id'], 'order_number' => $o['order_number'] ?? $o['external_order_id'], 'currency' => strtoupper($o['currency']),
                    'placed_at' => $o['placed_at'], 'tags' => $o['tags'] ?? [], 'notes' => $o['notes'] ?? null, 'buyer_gstin' => $o['buyer_gstin'] ?? null, 'customs' => $o['customs'] ?? null, 'warehouse_id' => $o['warehouse_id'] ?? null, 'status' => 'new']);
                self::address($order, 'shipping', $o['shipping_address']);
                self::address($order, 'billing', $o['billing_address'] ?? $o['shipping_address']);
                self::items($order, $channel, $o['items']);
                self::event($order, 'created', null, 'new', $source);
                $order->update(['warehouse_id' => $order->warehouse_id ?? WarehousePicker::pick($order, $channel)?->id]);
                if (! empty($o['cancelled_at'])) {
                    $order->update(['status' => 'cancelled', 'cancelled_at' => $o['cancelled_at']]);
                } else {
                    OrderService::settle($order);
                    Stock::reserve($order);
                    if (! empty($o['hold_reason'])) {
                        OrderService::hold($order, $o['hold_reason'], $source);
                    }
                }
                self::log($order, 'read', 'succeeded', $o);
                Outbox::emit('order.created', $order, OrderView::event($order));

                return ['order' => $order->refresh(), 'result' => 'created'];
            }

            $shipped = Shipment::where('order_id', $order->id)->whereNotIn('status', ['draft', 'booking_failed', 'cancelled'])->exists();
            if (! empty($o['cancelled_at']) && $order->status !== 'cancelled') {
                $order->update(['source_updated_at' => $o['source_updated_at'], 'source_version' => $o['source_version'] ?? null]);
                if ($shipped) {
                    self::event($order, 'cancelled_in_store', $order->status, $order->status, $source, ['message' => 'Cancelled in the store after a courier was booked. Cancel the shipment too.']);
                    Outbox::emit('order.updated', $order, OrderView::event($order) + ['cancelled_in_store' => true]);
                } else {
                    OrderService::cancel($order, 'Cancelled in the store', $source);
                }

                return ['order' => $order->refresh(), 'result' => 'updated'];
            }
            // After booking, the parcel already carries the old amount and address, so only a note is made.
            if ($shipped) {
                $changed = $order->total_minor !== $total || $order->cod_amount_minor !== $cod;
                $order->update(['payment_status' => $money['payment_status'], 'source_updated_at' => $o['source_updated_at'], 'source_version' => $o['source_version'] ?? null]);
                if ($changed) {
                    self::event($order, 'changed_in_store', null, null, $source, ['message' => 'The amount changed in the store after booking.', 'total_minor' => $total, 'cod_amount_minor' => $cod]);
                }
                self::log($order, 'read', 'succeeded', $o);

                return ['order' => $order, 'result' => $changed ? 'updated' : 'unchanged'];
            }
            if (! empty($o['payment_unsure'])) {
                // The store does not say how the buyer pays, so what a person entered here stays.
                $cod = min($order->cod_amount_minor, $total);
                $money = ['cod_amount_minor' => $cod, 'payment_method' => $cod === 0 ? 'prepaid' : ($cod < $total ? 'partial_cod' : 'cod'), 'payment_status' => $order->payment_status] + $money;
            }
            $before = $order->store_shipment;
            $order->update($money + ['customer_id' => $customer?->id ?? $order->customer_id]);
            Stock::release($order);
            self::address($order, 'shipping', $o['shipping_address']);
            self::address($order, 'billing', $o['billing_address'] ?? $o['shipping_address']);
            self::items($order, $channel, $o['items']);
            if ($order->status !== 'cancelled') {
                OrderService::settle($order);
                Stock::reserve($order);
            }
            $now = $order->store_shipment;
            if ($now && ($now['state'] !== ($before['state'] ?? null) || ($now['awb'] ?? null) !== ($before['awb'] ?? null))) {
                self::event($order, 'store_shipment', null, null, $source, ['reason' => implode(', ', array_filter([ucfirst($now['state']), $now['courier'] ?? null, $now['awb'] ?? null]))]);
            } else {
                self::event($order, 'updated', null, null, $source);
            }
            self::log($order, 'read', 'succeeded', $o);
            Outbox::emit('order.updated', $order, OrderView::event($order));

            return ['order' => $order->refresh(), 'result' => 'updated'];
        });
    }

    private static function customer(array $a, bool $isNew): ?Customer
    {
        $phone = Phone::e164($a['phone'] ?? null, $a['country']);
        if (! $phone) {
            return null;
        }
        $hash = Phone::hash($phone);
        $c = Customer::where('phone_hash', '\\x'.bin2hex($hash))->first() ?? Customer::create(['phone_hash' => $hash, 'name' => $a['name'], 'phone_e164' => $phone, 'email' => $a['email'] ?? null]);
        if ($isNew) {
            $c->increment('order_count');
        }
        if (! empty($a['email']) && $c->email !== $a['email']) {
            $c->update(['email' => $a['email']]);
        }

        return $c;
    }

    public static function address(Order $order, string $type, array $a): OrderAddress
    {
        $check = AddressCheck::assess($a);

        return OrderAddress::updateOrCreate(['order_id' => $order->id, 'type' => $type], ['name' => $a['name'], 'phone_e164' => Phone::e164($a['phone'] ?? null, $a['country'] ?? 'IN'), 'line1' => $a['line1'], 'line2' => $a['line2'] ?? null, 'landmark' => $a['landmark'] ?? null,
            'city' => $check['city'], 'state' => $check['state'], 'postal_code' => $a['postal_code'] ?? null, 'country' => strtoupper($a['country'] ?? 'IN'), 'quality' => $check['quality']]);
    }

    private static function items(Order $order, SalesChannel $channel, array $items): void
    {
        $keep = [];
        foreach ($items as $i) {
            $sku = self::sku($channel, $i);
            $gross = $i['unit_price_minor'] * $i['quantity'] - ($i['discount_minor'] ?? 0);
            $row = OrderItem::updateOrCreate(['order_id' => $order->id, 'external_item_id' => (string) $i['external_item_id']], ['sku_id' => $sku?->id, 'name' => $i['name'], 'quantity' => $i['quantity'], 'cancelled_quantity' => min($i['quantity'], $i['cancelled_quantity'] ?? 0),
                'unit_price_minor' => $i['unit_price_minor'], 'discount_minor' => $i['discount_minor'] ?? 0, 'tax_minor' => $i['tax_minor'] ?? 0, 'total_minor' => $i['total_minor'] ?? max(0, $gross), 'hsn_code' => $i['hsn_code'] ?? $sku?->product?->hsn_code]);
            $keep[] = $row->id;
        }
        // An item removed in the store is kept with quantity cancelled if anything refers to it.
        foreach (OrderItem::where('order_id', $order->id)->whereNotIn('id', $keep)->get() as $gone) {
            $gone->shipmentItems()->exists() ? $gone->update(['cancelled_quantity' => $gone->quantity - $gone->fulfilled_quantity]) : $gone->delete();
        }
    }

    private static function sku(SalesChannel $channel, array $i): ?Sku
    {
        if (! empty($i['external_product_id'])) {
            $l = ChannelListing::firstOrNew(['sales_channel_id' => $channel->id, 'external_product_id' => $i['external_product_id'], 'external_variant_id' => $i['external_variant_id'] ?? '']);
            $l->external_sku = $i['sku'] ?? null;
            $l->sku_id ??= empty($i['sku']) ? null : Sku::where('code', $i['sku'])->value('id');
            $l->save();
            if ($l->sku_id) {
                return Sku::with('product')->find($l->sku_id);
            }
        }

        return empty($i['sku']) ? null : Sku::with('product')->where('code', $i['sku'])->first();
    }

    public static function event(Order $o, string $type, ?string $from, ?string $to, string $source, ?array $data = null): void
    {
        OrderEvent::create(['order_id' => $o->id, 'event_type' => $type, 'from_status' => $from, 'to_status' => $to, 'source' => $source, 'data' => $data]);
    }

    private static function log(Order $order, string $op, string $status, array $o, ?string $error = null): void
    {
        OrderSyncEvent::create(['order_id' => $order->id, 'direction' => 'inbound', 'operation' => $op, 'status' => $status, 'external_version' => isset($o['source_version']) ? (string) $o['source_version'] : null, 'error' => $error]);
    }
}
