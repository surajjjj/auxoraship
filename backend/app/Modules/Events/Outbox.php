<?php

namespace App\Modules\Events;

use App\Models\OutboxEvent;
use App\Support\Tenancy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Domain events are saved in the same transaction as the change, then sent out by a worker. */
final class Outbox
{
    /** The same names as in the public API document. */
    public const TYPES = [
        'order.created', 'order.updated', 'order.held', 'order.cancelled', 'order.cod_confirmed', 'order.cod_declined', 'order.fulfillment_synced', 'order.sync_failed',
        'shipment.created', 'shipment.booked', 'shipment.booking_failed', 'shipment.booking_unknown', 'shipment.cancelled', 'shipment.cancel_failed', 'shipment.label_ready', 'shipment.exception_opened',
        'pickup.confirmed', 'pickup.failed', 'pickup.missed', 'manifest.closed',
        'tracking.picked_up', 'tracking.in_transit', 'tracking.out_for_delivery', 'tracking.delivered', 'tracking.delayed',
        'ndr.opened', 'ndr.action_accepted', 'ndr.action_rejected', 'ndr.resolved', 'rto.initiated', 'rto.delivered',
        'return.requested', 'return.approved', 'return.received', 'return.inspected', 'refund.processed',
        'wallet.low_balance', 'courier_invoice.imported', 'weight_discrepancy.opened', 'cod_remittance.received', 'reconciliation.mismatch_found',
        'inventory.changed', 'inventory.low_stock', 'integration.connected', 'integration.error', 'automation.run_failed', 'webhook.test',
    ];

    public static function emit(string $type, Model $about, array $data): OutboxEvent
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException("Unknown event $type");
        }

        return DB::transaction(function () use ($type, $about, $data) {
            // One writer at a time for each record, so the sequence has no gaps or repeats.
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$about->getTable().$about->getKey()]);
            $n = (int) OutboxEvent::where('aggregate_type', $about->getTable())->where('aggregate_id', $about->getKey())->max('sequence');
            $e = OutboxEvent::create(['event_type' => $type, 'aggregate_type' => $about->getTable(), 'aggregate_id' => $about->getKey(), 'sequence' => $n + 1, 'payload' => $data, 'occurred_at' => now()]);
            PublishEvents::dispatch();

            return $e;
        });
    }

    /** The JSON body that customers receive. */
    public static function body(OutboxEvent $e): array
    {
        return ['id' => $e->id, 'type' => $e->event_type, 'version' => $e->event_version, 'occurred_at' => $e->occurred_at->utc()->format('Y-m-d\TH:i:s\Z'), 'tenant_id' => Tenancy::require(),
            'aggregate' => ['type' => $e->aggregate_type, 'id' => $e->aggregate_id], 'sequence' => $e->sequence, 'data' => (object) $e->payload];
    }
}
