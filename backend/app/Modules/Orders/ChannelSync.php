<?php

namespace App\Modules\Orders;

use App\Models\Awb;
use App\Models\IntegrationAccount;
use App\Models\Order;
use App\Models\OrderSyncEvent;
use App\Models\SalesChannel;
use App\Models\Shipment;
use App\Models\SyncCursor;
use App\Models\SyncRun;
use App\Modules\Connectors\Registry;
use App\Modules\Connectors\Result;
use App\Modules\Events\Outbox;
use App\Modules\Tracking\Tracker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

/** Reads orders from stores and writes tracking back. */
final class ChannelSync
{
    public static function fromWebhook(IntegrationAccount $a, array $w): bool
    {
        $order = $w['order'];
        if (! $order && $w['order_id']) {
            $r = Registry::safely($a, fn () => Registry::channel($a)->order($w['order_id']));
            if ($r->code === 'not_found') {
                return false;
            }
            if (! $r->isOk()) {
                throw new \RuntimeException('Could not read the order from the store: '.$r->message);
            }
            $order = $r->data['order'];
        }

        return $order ? self::take(SalesChannel::where('integration_account_id', $a->id)->firstOrFail(), $order, 'webhook') !== null : false;
    }

    /** Stores one order. Returns null when it is outside what we import. */
    public static function take(SalesChannel $c, array $order, string $source): ?string
    {
        if (empty($order['items']) || ($c->import_from && CarbonImmutable::parse($order['placed_at'] ?? 'now')->lt($c->import_from) && ! Order::where('sales_channel_id', $c->id)->where('external_order_id', $order['external_order_id'])->exists())) {
            return null; // Nothing to ship, or older than the chosen start date.
        }
        if (empty($order['shipping_address'])) {
            $order['shipping_address'] = ['name' => 'No address', 'line1' => '-', 'country' => 'IN', 'phone' => null, 'postal_code' => null];
        }
        $v = Validator::make($order, OrderIngestor::RULES);
        if ($v->fails()) {
            throw new \RuntimeException('Order '.($order['order_number'] ?? $order['external_order_id'] ?? '?').': '.$v->errors()->first());
        }

        return OrderIngestor::ingest($c, $order, $source)['result'];
    }

    /** Reads everything that changed since the last run. Stops after 40 pages and goes on in the next run. */
    public static function pull(IntegrationAccount $a, string $mode = 'poll', ?string $since = null): SyncRun
    {
        $lock = Cache::lock('sync:'.$a->id, 600);
        $run = SyncRun::create(['integration_account_id' => $a->id, 'resource' => 'orders', 'mode' => $mode, 'status' => 'running']);
        if (! $lock->get()) {
            $run->update(['status' => 'partial', 'error' => 'Another sync is still running.', 'finished_at' => now()]);

            return $run;
        }
        try {
            $channel = SalesChannel::where('integration_account_id', $a->id)->firstOrFail();
            $cur = SyncCursor::firstOrCreate(['integration_account_id' => $a->id, 'resource' => 'orders']);
            $cursor = $since ? null : $cur->cursor_value;
            $adapter = Registry::channel($a);
            $errors = [];
            $read = $changed = 0;
            for ($page = 0; $page < 40; $page++) {
                $r = Registry::safely($a, fn () => $adapter->changedOrders($cursor, $since ?? $channel->import_from?->utc()->toIso8601ZuluString()));
                if (! $r->isOk()) {
                    $run->update(['status' => $page ? 'partial' : 'failed', 'error' => $r->message, 'read_count' => $read, 'changed_count' => $changed, 'finished_at' => now()]);
                    $cur->update(['last_polled_at' => now(), 'next_poll_at' => now()->addMinutes(10)]);

                    return $run;
                }
                foreach ($r->data['orders'] as $o) {
                    $read++;
                    try {
                        $changed += in_array(self::take($channel, $o, $mode), ['created', 'updated'], true) ? 1 : 0;
                    } catch (\RuntimeException $e) {
                        $errors[] = mb_substr($e->getMessage(), 0, 200);
                    }
                }
                $cursor = $r->data['cursor'];
                if (! $since) {
                    $cur->update(['cursor_value' => $cursor]);
                }
                if (! $r->data['more']) {
                    break;
                }
            }
            $cur->update(['last_polled_at' => now(), 'next_poll_at' => now()->addMinutes($page >= 40 ? 0 : 5)]);
            $run->update(['status' => $errors ? 'partial' : 'succeeded', 'read_count' => $read, 'changed_count' => $changed, 'error_count' => count($errors), 'error' => $errors ? implode("\n", array_slice($errors, 0, 5)) : null, 'finished_at' => now()]);

            return $run;
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'finished_at' => now()]);
            throw $e;
        } finally {
            $lock->release();
        }
    }

    /** Sends AWB numbers to the store. Safe to repeat: a finished write is not sent again. */
    public static function pushTracking(Shipment $s): Result
    {
        $order = Order::findOrFail($s->order_id);
        $channel = SalesChannel::findOrFail($order->sales_channel_id);
        if (! $channel->integration_account_id || $s->is_test || $s->direction !== 'forward') {
            return Result::unavailable('There is no store to update.');
        }
        $key = 'fulfil:'.$s->id;
        if (OrderSyncEvent::where('order_id', $order->id)->where('operation', $key)->where('status', 'succeeded')->exists()) {
            return Result::ok();
        }
        $a = IntegrationAccount::findOrFail($channel->integration_account_id);
        $items = $s->shipmentItems()->with('orderItem')->get()->groupBy('order_item_id')->map(fn ($g) => ['external_item_id' => $g[0]->orderItem->external_item_id, 'quantity' => $g->sum('quantity')])->values()->all();
        $r = Registry::safely($a, fn () => Registry::channel($a)->fulfil(['external_order_id' => $order->external_order_id, 'items' => $items, 'awbs' => Awb::where('shipment_id', $s->id)->where('status', 'assigned')->pluck('awb_number')->all(),
            'courier' => $s->courierService?->courier?->name ?? $s->courierService?->name ?? 'Courier', 'tracking_url' => Tracker::publicUrl($s), 'complete' => $order->orderItems->every(fn ($i) => $i->fulfilled_quantity + $i->cancelled_quantity >= $i->quantity)]));
        $done = $r->isOk() || $r->code === 'nothing_to_fulfil';
        OrderSyncEvent::create(['order_id' => $order->id, 'direction' => 'outbound', 'operation' => $key, 'status' => $done ? 'succeeded' : 'failed', 'error' => $r->message, 'payload_ref' => $r->requestId]);
        Outbox::emit($done ? 'order.fulfillment_synced' : 'order.sync_failed', $order, OrderView::event($order) + ['shipment_id' => $s->id, 'error' => $done ? null : $r->message]);

        return $r;
    }
}
