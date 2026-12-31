<?php

namespace App\Modules\Shipments\Http;

use App\Models\Awb;
use App\Models\BookingAttempt;
use App\Models\BulkJob;
use App\Models\CourierService;
use App\Models\Document;
use App\Models\ImportJob;
use App\Models\IntegrationAccount;
use App\Models\Manifest;
use App\Models\ManifestShipment;
use App\Models\Order;
use App\Models\Package;
use App\Models\Pickup;
use App\Models\PickupShipment;
use App\Models\ReportExport;
use App\Models\Shipment;
use App\Models\ShipmentException;
use App\Models\Warehouse;
use App\Models\WarehouseProviderLocation;
use App\Modules\Connectors\Accounts;
use App\Modules\Connectors\Registry;
use App\Modules\Events\Outbox;
use App\Modules\Files\Http\FileController;
use App\Modules\Intelligence\Http\InsightController;
use App\Modules\Orders\OrderService;
use App\Modules\Rates\Allocator;
use App\Modules\Rates\Http\RateController;
use App\Modules\Rates\RateEngine;
use App\Modules\Shipments\BookingService;
use App\Modules\Shipments\BulkAction;
use App\Modules\Shipments\Documents;
use App\Modules\Shipments\ShipmentService;
use App\Modules\Shipments\ShipmentView;
use App\Modules\Tracking\Tracker;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Listing;
use App\Support\Problem;
use App\Support\Scope;
use App\Support\Sequence;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ShipmentController
{
    private const WITH = ['packages', 'awbs', 'courierService.courier', 'courierService.integrationAccount', 'order'];

    public function index(Request $r)
    {
        $q = Scope::shipments()->with(self::WITH);
        Listing::filter($r, $q, ['status', 'order_id', 'direction', 'payment_method', 'courier_service_id', 'warehouse_id']);
        Listing::dates($r, $q, 'shipments.created_at', 'created');
        if ($a = trim((string) $r->query('awb'))) {
            $q->whereIn('id', Awb::where('awb_number', $a)->select('shipment_id'));
        }
        if ($s = trim((string) $r->query('q'))) {
            $q->where(fn ($x) => $x->where('number', 'ilike', '%'.addcslashes($s, '%_\\').'%')->orWhereIn('id', Awb::where('awb_number', 'ilike', addcslashes($s, '%_\\').'%')->select('shipment_id'))->orWhereIn('order_id', Order::where('order_number', 'ilike', '%'.addcslashes($s, '%_\\').'%')->select('id')));
        }
        if ($id = $r->query('integration_account_id')) {
            $q->whereIn('courier_service_id', CourierService::where('integration_account_id', $id)->select('id'));
        }
        if ($r->has('is_test')) {
            $q->where('is_test', $r->boolean('is_test'));
        }
        if ($r->boolean('exceptions')) {
            $q->whereIn('id', ShipmentException::where('status', '!=', 'resolved')->select('shipment_id'));
        }

        return Listing::page($r, $q, ShipmentView::brief(...));
    }

    public function counts()
    {
        return response()->json(Scope::shipments()->toBase()->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status'));
    }

    public function show(string $id)
    {
        return response()->json(ShipmentView::full(Scope::shipments()->findOrFail($id)));
    }

    public function store(Request $r)
    {
        $d = $r->validate(array_replace(RateController::PACKAGES, ['packages' => 'nullable|array|min:1|max:20']) + ['order_id' => 'required|uuid', 'warehouse_id' => 'nullable|uuid', 'rate_quote_id' => 'nullable|uuid', 'courier_service_id' => 'nullable|uuid', 'override_reason' => 'nullable|string|max:300', 'book' => 'boolean', 'eway_bill_number' => 'nullable|string|max:30']);
        if (isset($d['warehouse_id'])) {
            Scope::warehouse($d['warehouse_id']);
        }
        $s = ShipmentService::create(Scope::orders()->findOrFail($d['order_id']), $d);
        if ($d['book'] ?? true) {
            try {
                $s = BookingService::start($s, $d['rate_quote_id'] ?? null, $d['courier_service_id'] ?? null, $d['override_reason'] ?? null);
            } catch (Problem $e) {
                ShipmentService::dropDraft($s);
                OrderService::settle($s->order);
                throw $e;
            }
        }

        return response()->json(ShipmentView::full($s->refresh()), 202);
    }

    public function compare(string $id)
    {
        $s = Scope::shipments()->findOrFail($id);
        $req = BookingService::compare($s);
        $x = Allocator::suggest($req, $s->order);

        return response()->json(RateEngine::present($req) + ['suggestion' => $x['quote'] ? ['quote_id' => $x['quote']->id, 'courier_service_id' => $x['quote']->courier_service_id, 'why' => $x['why']] : null]);
    }

    public function book(Request $r, string $id)
    {
        $d = $r->validate(['rate_quote_id' => 'nullable|uuid', 'courier_service_id' => 'nullable|uuid', 'override_reason' => 'nullable|string|max:300']);
        $s = BookingService::start(Scope::shipments()->findOrFail($id), $d['rate_quote_id'] ?? null, $d['courier_service_id'] ?? null, $d['override_reason'] ?? null);

        return response()->json(ShipmentView::full($s->refresh()), 202);
    }

    public function cancel(string $id)
    {
        return response()->json(ShipmentView::full(BookingService::cancel(Scope::shipments()->findOrFail($id))->refresh()), 202);
    }

    /** For a booking without a clear answer: ask again, give the AWB from the courier panel, or confirm that it does not exist. */
    public function resolve(Request $r, string $id)
    {
        $d = $r->validate(['action' => 'required|in:ask,awb,not_booked', 'awb_numbers' => 'required_if:action,awb|array|min:1|max:20', 'awb_numbers.*' => 'string|max:60', 'note' => 'required_if:action,not_booked|nullable|string|min:10|max:500']);
        $s = Scope::shipments()->where('status', 'booking_unknown')->findOrFail($id);
        $a = BookingAttempt::where('shipment_id', $s->id)->where('status', 'unknown')->firstOrFail();
        if ($d['action'] === 'ask') {
            $x = BookingService::resolve($a);
            if ($a->refresh()->status === 'unknown') {
                throw Problem::conflict('still_unknown', $x->message ?? 'The courier still has no clear answer.');
            }
        } elseif ($d['action'] === 'awb') {
            BookingService::attachAwb($s, $d['awb_numbers']);
        } else {
            BookingService::notBooked($a, 'Checked in the courier panel: '.$d['note']);
            Audit::log('shipment.marked_not_booked', $s, null, ['note' => $d['note']]);
        }

        return $this->show($id);
    }

    public function bulkBook(Request $r)
    {
        // The IDs can be orders or drafts. Each one is booked on its own, so one failure does not stop the rest.
        return $this->bulk($r, 'book', 500);
    }

    public function bulkCancel(Request $r)
    {
        return $this->bulk($r, 'cancel', 500);
    }

    public function labels(Request $r)
    {
        return $this->bulk($r, 'labels', 500);
    }

    private function bulk(Request $r, string $type, int $max)
    {
        $d = $r->validate(['ids' => "required|array|min:1|max:$max", 'ids.*' => 'uuid|distinct', 'size' => 'nullable|in:A4,A6', 'courier_service_id' => 'nullable|uuid', 'override_reason' => 'nullable|string|max:300']);
        if (! empty($d['courier_service_id'])) {
            CourierService::findOrFail($d['courier_service_id']);
        }
        $j = BulkJob::create(['type' => $type, 'total' => count($d['ids']), 'created_by' => Actor::current()->userId()]);
        BulkAction::dispatch($j->id, $d['ids'], ['size' => $d['size'] ?? Settings::get('label_size'), 'courier_service_id' => $d['courier_service_id'] ?? null, 'override_reason' => $d['override_reason'] ?? null], Actor::current());

        return response()->json(self::job($j->refresh()), 202);
    }

    public static function job(BulkJob $j): array
    {
        return $j->only('id', 'total', 'succeeded', 'failed', 'type', 'created_at') + ['status' => $j->status === 'completed' && $j->failed ? ($j->succeeded ? 'partly_failed' : 'failed') : $j->status, 'results' => $j->results ?? []];
    }

    public function jobStatus(string $id)
    {
        if ($j = BulkJob::when(Scope::sandbox(), fn ($q) => $q->where('created_by', null))->find($id)) {
            $out = self::job($j);
            $doc = collect($j->results)->firstWhere('document_id');

            return response()->json($out + ['document' => $doc ? Documents::present(Document::findOrFail($doc['document_id'])) : null]);
        }
        if ($j = ImportJob::find($id)) {
            return response()->json(FileController::import($j, true));
        }

        $e = ReportExport::findOrFail($id);
        InsightController::type($e->type);

        return response()->json(FileController::report($e));
    }

    public function documents(Request $r, string $id)
    {
        $s = Scope::shipments()->findOrFail($id);
        if ($s->provider_confirmed_at && $s->status !== 'cancelled') {
            Documents::label($s);
            Documents::customs($s);
        }

        return Listing::page($r, Document::where('shipment_id', $s->id), Documents::present(...));
    }

    // ---- Exceptions

    public function resolveException(Request $r, string $id)
    {
        $x = ShipmentException::findOrFail($id);
        $x->fill(['status' => 'resolved', 'resolved_at' => now()]);
        Audit::save('exception.resolved', $x);

        return response()->json($x);
    }

    // ---- Pickups

    private static function pickup(Pickup $p): array
    {
        return $p->only('id', 'status', 'pickup_date', 'slot_start', 'slot_end', 'provider_pickup_id', 'expected_packages', 'warehouse_id', 'integration_account_id', 'created_at') + ['warehouse' => $p->warehouse->name, 'account' => $p->integrationAccount->label, 'shipments' => $p->pickupShipments()->count()];
    }

    public function pickups(Request $r)
    {
        return Listing::page($r, Listing::filter($r, Pickup::with('warehouse', 'integrationAccount'), ['status', 'warehouse_id']), self::pickup(...));
    }

    public function storePickup(Request $r)
    {
        $d = $r->validate(['warehouse_id' => 'required|uuid', 'integration_account_id' => 'required|uuid', 'pickup_date' => 'required|date|after_or_equal:'.now('Asia/Kolkata')->toDateString(), 'slot_start' => 'nullable|date_format:H:i', 'slot_end' => 'nullable|date_format:H:i', 'shipment_ids' => 'required|array|min:1|max:1000', 'shipment_ids.*' => 'uuid|distinct']);
        Scope::warehouse($d['warehouse_id']);
        $a = IntegrationAccount::where('kind', 'courier')->where('status', 'active')->findOrFail($d['integration_account_id']);
        $w = Warehouse::findOrFail($d['warehouse_id']);
        $list = $this->together($d['shipment_ids'], $w->id, $a->id, ['booked']);
        $boxes = (int) Package::whereIn('shipment_id', $list->pluck('id'))->count();
        $p = DB::transaction(function () use ($d, $list, $boxes) {
            $p = Pickup::create(['warehouse_id' => $d['warehouse_id'], 'integration_account_id' => $d['integration_account_id'], 'pickup_date' => $d['pickup_date'], 'slot_start' => $d['slot_start'] ?? null, 'slot_end' => $d['slot_end'] ?? null, 'expected_packages' => $boxes]);
            foreach ($list as $s) {
                PickupShipment::create(['pickup_id' => $p->id, 'shipment_id' => $s->id]);
            }

            return $p;
        });
        $loc = WarehouseProviderLocation::where('warehouse_id', $w->id)->where('integration_account_id', $a->id)->value('provider_location_id') ?? $w->name;
        $x = Registry::safely($a, fn () => Registry::courier($a)->pickup(['date' => $p->pickup_date->toDateString(), 'slot_start' => $d['slot_start'] ?? null, 'slot_end' => $d['slot_end'] ?? null, 'location_id' => $loc, 'packages' => $boxes,
            'weight_g' => (int) Package::whereIn('shipment_id', $list->pluck('id'))->sum('weight_g'), 'warehouse' => Accounts::warehouse($w),
            'shipments' => $list->map(fn ($s) => ['awb' => $s->awbs->firstWhere('is_primary', true)?->awb_number, 'ref' => $s->provider_shipment_id, 'service_code' => $s->courierService->provider_service_code, 'payment_method' => $s->payment_method])->all()]));
        $p->update(['status' => $x->isOk() ? 'confirmed' : 'failed', 'provider_pickup_id' => $x->data['pickup_id'] ?? null]);
        Outbox::emit($x->isOk() ? 'pickup.confirmed' : 'pickup.failed', $p, ['pickup_id' => $p->id, 'pickup_date' => $p->pickup_date->toDateString(), 'packages' => $boxes, 'error' => $x->message]);
        if ($x->isOk()) {
            Shipment::whereIn('id', $list->pluck('id'))->where('status', 'booked')->update(['status' => 'pickup_scheduled']);
        }

        return response()->json(self::pickup($p->refresh()) + ['error' => $x->message], 202);
    }

    /** All shipments must leave the same warehouse with the same courier account. */
    private function together(array $ids, string $warehouse, string $account, array $status)
    {
        $list = Scope::shipments()->whereIn('id', $ids)->with('courierService', 'awbs')->get();
        foreach ($ids as $k => $id) {
            $s = $list->firstWhere('id', $id) ?? throw Problem::invalid("shipment_ids.$k", 'This shipment does not exist.');
            if ($s->warehouse_id !== $warehouse || $s->courierService?->integration_account_id !== $account || $s->direction === 'reverse') {
                throw Problem::invalid("shipment_ids.$k", "{$s->number} belongs to another warehouse or courier.");
            }
            if (! in_array($s->status, $status, true)) {
                throw Problem::invalid("shipment_ids.$k", "{$s->number} is ".str_replace('_', ' ', $s->status).'.');
            }
        }

        return $list;
    }

    // ---- Manifests

    private static function manifest(Manifest $m): array
    {
        return $m->only('id', 'number', 'status', 'warehouse_id', 'integration_account_id', 'closed_at', 'handed_over_at', 'receiver_name', 'created_at') + ['shipment_count' => $m->manifestShipments()->count(), 'warehouse' => $m->warehouse->name, 'account' => $m->integrationAccount->label, 'document' => $m->document_id ? Documents::present(Document::findOrFail($m->document_id)) : null];
    }

    public function manifests(Request $r)
    {
        return Listing::page($r, Listing::filter($r, Manifest::with('warehouse', 'integrationAccount'), ['status', 'warehouse_id']), self::manifest(...));
    }

    public function storeManifest(Request $r)
    {
        $d = $r->validate(['warehouse_id' => 'required|uuid', 'integration_account_id' => 'required|uuid', 'shipment_ids' => 'required|array|min:1|max:1000', 'shipment_ids.*' => 'uuid|distinct']);
        Scope::warehouse($d['warehouse_id']);
        $list = $this->together($d['shipment_ids'], $d['warehouse_id'], $d['integration_account_id'], ['booked', 'pickup_scheduled']);
        if ($on = ManifestShipment::whereIn('shipment_id', $list->pluck('id'))->first()) {
            throw Problem::conflict('already_on_manifest', $list->firstWhere('id', $on->shipment_id)->number.' is already on a manifest.');
        }
        $m = DB::transaction(function () use ($d, $list) {
            $m = Manifest::create(['number' => Sequence::number('MAN'), 'warehouse_id' => $d['warehouse_id'], 'integration_account_id' => $d['integration_account_id']]);
            foreach ($list as $s) {
                ManifestShipment::create(['manifest_id' => $m->id, 'shipment_id' => $s->id]);
            }

            return $m;
        });

        return response()->json(self::manifest($m->refresh()), 201);
    }

    public function closeManifest(string $id)
    {
        return DB::transaction(function () use ($id) {
            $m = Manifest::where('id', $id)->lockForUpdate()->firstOrFail();
            if ($m->status !== 'open') {
                throw Problem::conflict('already_closed', 'This manifest is already closed.');
            }
            // Cancelled parcels are taken off before printing.
            ManifestShipment::where('manifest_id', $m->id)->whereIn('shipment_id', Shipment::whereIn('status', ['cancelled', 'cancel_requested'])->select('id'))->delete();
            $list = Shipment::whereIn('id', ManifestShipment::where('manifest_id', $m->id)->select('shipment_id'))->with(['awbs', 'packages', 'order.orderAddresses', 'courierService'])->orderBy('number')->get();
            if ($list->isEmpty()) {
                throw Problem::conflict('empty', 'All shipments on this manifest are cancelled.');
            }
            $m->closed_at = now();
            $doc = Documents::store('manifest', Documents::manifest($m, $list), 'application/pdf', null, 'auxoraship', 'A4');
            $m->update(['status' => 'closed', 'document_id' => $doc->id]);
            Audit::log('manifest.closed', $m, null, ['shipments' => $list->count()]);
            Outbox::emit('manifest.closed', $m, ['manifest_id' => $m->id, 'number' => $m->number, 'shipments' => $list->pluck('number')->all()]);

            return response()->json(self::manifest($m));
        });
    }

    public function handOver(Request $r, string $id)
    {
        $d = $r->validate(['receiver_name' => 'required|string|max:120']);
        $m = Manifest::where('status', 'closed')->findOrFail($id);
        foreach (Shipment::whereIn('id', ManifestShipment::where('manifest_id', $m->id)->select('shipment_id'))->get() as $s) {
            ShipmentService::dispatched($s);
        }
        $m->update(['status' => 'handed_over', 'handed_over_at' => now()] + $d);
        Audit::log('manifest.handed_over', $m, null, $d);

        return response()->json(self::manifest($m));
    }

    // ---- Tracking

    private static function tracking(Awb $a): array
    {
        $s = Scope::shipments()->with(self::WITH)->findOrFail($a->shipment_id);

        return ['awb_number' => $a->awb_number, 'status' => $s->status, 'courier_name' => $s->courierService?->courier?->name ?? $s->courierService?->integrationAccount?->label, 'promised_delivery_on' => $s->promised_delivery_on?->toDateString(), 'last_checked_at' => $s->last_tracked_at, 'shipment_id' => $s->id, 'shipment_number' => $s->number, 'order_number' => $s->order->order_number, 'is_test' => $s->is_test, 'tracking_url' => Tracker::publicUrl($s),
            'events' => $s->trackingEvents()->orderByDesc('occurred_at')->get()->map(fn ($e) => $e->only('canonical_status', 'provider_status', 'location', 'remarks', 'occurred_at', 'source'))];
    }

    public function track(string $awb)
    {
        return response()->json(self::tracking(Awb::where('awb_number', $awb)->whereNotNull('shipment_id')->orderByDesc('created_at')->first() ?? throw Problem::notFound('AWB')));
    }

    public function refresh(string $id)
    {
        $s = Scope::shipments()->findOrFail($id);
        $a = Awb::where('shipment_id', $s->id)->where('is_primary', true)->where('status', 'assigned')->first() ?? throw Problem::conflict('no_awb', 'This shipment has no AWB yet.');
        try {
            $r = Tracker::refresh($a);
        } catch (\RuntimeException $e) {
            throw Problem::conflict('courier_not_answering', $e->getMessage());
        }
        if (! $r->isOk()) {
            throw Problem::conflict($r->code, (string) $r->message);
        }

        return response()->json(self::tracking($a), 202);
    }

    /** Only for test shipments: a real parcel's status comes from the courier and cannot be typed in. */
    public function testScan(Request $r, string $id)
    {
        $d = $r->validate(['status' => 'required|in:picked_up,in_transit,out_for_delivery,ndr,delivered,rto_initiated,rto_in_transit,rto_delivered,lost,damaged', 'location' => 'nullable|string|max:120', 'remarks' => 'nullable|string|max:300']);
        $s = Scope::shipments()->where('is_test', true)->find($id) ?? throw Problem::conflict('real_shipment', 'Only test shipments can get a test scan.');
        $a = Awb::where('shipment_id', $s->id)->where('is_primary', true)->where('status', 'assigned')->firstOrFail();
        Tracker::record($a, [['status' => $d['status'], 'text' => 'Test scan: '.str_replace('_', ' ', $d['status']), 'canonical' => $d['status'], 'code' => null, 'location' => $d['location'] ?? null, 'remarks' => $d['remarks'] ?? null, 'at' => now()->toIso8601String()]], 'manual');

        return $this->show($id);
    }
}
