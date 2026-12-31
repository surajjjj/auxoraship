<?php

namespace App\Modules\Ndr\Http;

use App\Models\Membership;
use App\Models\NdrAction;
use App\Models\NdrCase;
use App\Models\RtoRecord;
use App\Models\Shipment;
use App\Modules\Ndr\NdrService;
use App\Modules\Returns\ReturnService;
use App\Support\Audit;
use App\Support\Listing;
use App\Support\Problem;
use App\Support\Scope;
use Illuminate\Http\Request;

final class NdrController
{
    private const WITH = ['shipment.order.orderAddresses', 'shipment.awbs', 'shipment.courierService.courier'];

    private static function find(string $id): NdrCase
    {
        return NdrCase::whereIn('shipment_id', Scope::shipments()->select('shipments.id'))->findOrFail($id);
    }

    public function index(Request $r)
    {
        $q = NdrCase::with(self::WITH)->whereIn('shipment_id', Scope::shipments()->select('shipments.id'));
        Listing::filter($r, $q, ['status', 'reason', 'shipment_id', 'assigned_to']);
        if ($r->boolean('late')) {
            $q->where('respond_by', '<', now())->whereIn('status', ['open', 'awaiting_customer']);
        }
        if ($r->boolean('customer_asked')) {
            $q->whereIn('id', NdrAction::where('requested_by', 'customer')->where('status', 'queued')->select('ndr_case_id'));
        }

        return Listing::page($r, $q, NdrService::present(...), ['created_at' => 'created_at', 'respond_by' => 'respond_by']);
    }

    public function show(string $id)
    {
        return response()->json(NdrService::present(self::find($id), true));
    }

    public function act(Request $r, string $id)
    {
        $d = $r->validate(['action' => 'required|in:reattempt,reschedule,update_address,update_phone,return_to_origin,contact_customer', 'reschedule_on' => 'nullable|date_format:Y-m-d|after:today', 'address' => 'nullable|array', 'address.line1' => 'required_with:address|string|max:300', 'address.line2' => 'nullable|string|max:300', 'address.landmark' => 'nullable|string|max:200', 'address.city' => 'nullable|string|max:120', 'address.state' => 'nullable|string|max:120', 'address.postal_code' => 'nullable|string|max:12', 'phone' => 'nullable|string|max:20', 'note' => 'nullable|string|max:300']);
        $a = NdrService::act(self::find($id), $d);

        return response()->json($a->only('id', 'action', 'status', 'payload', 'requested_by', 'provider_response', 'created_at'), 202);
    }

    /** Sends what the buyer asked for on the tracking page. */
    public function send(string $id, string $action)
    {
        return response()->json(NdrService::send(NdrAction::where('ndr_case_id', self::find($id)->id)->findOrFail($action))->only('id', 'action', 'status', 'provider_response'), 202);
    }

    public function assign(Request $r, string $id)
    {
        $d = $r->validate(['user_id' => 'nullable|uuid']);
        $c = self::find($id);
        if (! empty($d['user_id'])) {
            Membership::where('user_id', $d['user_id'])->where('status', 'active')->firstOrFail();
        }
        $c->assigned_to = $d['user_id'] ?? null;
        Audit::save('ndr.assigned', $c);

        return $this->show($id);
    }

    public function rtos(Request $r)
    {
        $q = RtoRecord::with('shipment.order', 'shipment.awbs')->whereIn('shipment_id', Scope::shipments()->select('shipments.id'));
        if ($r->query('stock_result') === 'open') {
            $q->whereNull('stock_result')->whereNotNull('delivered_at');
        }

        return Listing::page($r, $q, self::rto(...), ['created_at' => 'created_at', 'initiated_at' => 'initiated_at']);
    }

    private static function rto(RtoRecord $x): array
    {
        $s = $x->shipment;

        return $x->only('id', 'shipment_id', 'reason', 'initiated_at', 'delivered_at', 'rto_charge_minor', 'stock_result', 'created_at') + ['shipment_number' => $s->number, 'shipment_status' => $s->status, 'order_number' => $s->order->order_number, 'awb' => $s->awbs->firstWhere('is_primary', true)?->awb_number, 'is_test' => $s->is_test, 'declared_value_minor' => $s->declared_value_minor];
    }

    public function receiveRto(Request $r, string $id)
    {
        $d = $r->validate(['result' => 'required|in:restocked,damaged,missing']);
        $x = RtoRecord::whereIn('shipment_id', Scope::shipments()->select('shipments.id'))->findOrFail($id);
        if (Shipment::find($x->shipment_id)->status !== 'rto_delivered') {
            throw Problem::conflict('not_back_yet', 'The courier has not delivered this parcel back yet.');
        }

        return response()->json(self::rto(ReturnService::receiveRto($x, $d['result'])->load('shipment.order', 'shipment.awbs')));
    }
}
