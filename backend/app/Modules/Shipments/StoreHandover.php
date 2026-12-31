<?php

namespace App\Modules\Shipments;

use App\Models\CourierService;
use App\Models\IntegrationAccount;
use App\Models\Order;
use App\Models\SalesChannel;
use App\Models\Warehouse;
use App\Modules\Connectors\Registry;
use App\Modules\Orders\OrderIngestor;
use App\Modules\Orders\OrderService;
use App\Support\Audit;
use App\Support\Problem;
use Illuminate\Support\Facades\DB;

/**
 * Takes an order over from a store that ships by itself. The store must say yes first and then never sends that order
 * to its own courier. Without a clear yes nothing is booked here, so one order never leaves twice.
 */
final class StoreHandover
{
    public static function take(Order $o): void
    {
        $by = empty($o->store_shipment['by']) ? '' : " through {$o->store_shipment['by']}";
        $no = fn (string $why) => Problem::conflict('shipped_by_store', "The store ships this order itself$by. $why");
        if ($o->store_shipment['state'] !== 'waiting' || ! empty($o->store_shipment['awb'])) {
            throw $no('It already has a courier there, so a second one is not booked here.');
        }
        $account = IntegrationAccount::find(SalesChannel::find($o->sales_channel_id)?->integration_account_id);
        if (! $account || ! Registry::channel($account)->canHandOver()) {
            throw $no('A second courier is not booked here.');
        }
        // An order is only taken when it can really leave from here. Otherwise nobody would ship it.
        if (! CourierService::where('is_enabled', true)->whereHas('integrationAccount', fn ($q) => $q->where('status', 'active')->where('environment', 'live'))->exists()) {
            throw $no('Connect a courier here first, then it can be assigned.');
        }
        if (in_array($o->status, ['on_hold', 'cancelled'], true)) {
            throw Problem::conflict('order_not_ready', $o->status === 'on_hold' ? 'This order is on hold. Release it first.' : 'This order is cancelled.');
        }
        if (! $o->warehouse_id || ! Warehouse::where('is_active', true)->whereKey($o->warehouse_id)->exists() || $o->orderAddresses()->where('type', 'shipping')->value('quality') === 'invalid') {
            throw Problem::conflict('order_not_ready', 'Fix the address or choose a warehouse first.');
        }
        $r = Registry::safely($account, fn () => Registry::channel($account)->handOver($o->external_order_id));
        if (! $r->isOk()) {
            throw $no($r->message ?: 'The store did not hand it over.');
        }
        DB::transaction(function () use ($o) {
            $o = Order::where('id', $o->id)->lockForUpdate()->firstOrFail();
            $was = $o->store_shipment;
            $o->update(['store_shipment' => null]);
            OrderService::settle($o);
            OrderIngestor::event($o, 'taken_from_store', null, null, 'system');
            Audit::log('order.taken_from_store', $o, ['store_shipment' => $was], ['store_shipment' => null]);
        });
        $o->refresh();
    }
}
