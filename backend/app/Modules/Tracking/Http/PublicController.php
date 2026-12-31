<?php

namespace App\Modules\Tracking\Http;

use App\Models\Awb;
use App\Models\CodConfirmation;
use App\Models\NdrAction;
use App\Models\NdrCase;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Modules\Ndr\NdrService;
use App\Modules\Orders\CodConfirm;
use App\Modules\Tracking\Tracker;
use App\Support\Problem;
use App\Support\PublicLink;
use App\Support\Settings;
use App\Support\Tenancy;
use Illuminate\Http\Request;

/** The buyer's tracking page. It shows no name, phone or address. */
final class PublicController
{
    private static function in(string $token, callable $work)
    {
        [$tenant, $id] = Tracker::open($token) ?? throw Problem::notFound('Parcel');

        return Tenancy::run($tenant, fn () => $work(Shipment::whereNotNull('provider_confirmed_at')->with('order.orderAddresses', 'courierService.courier', 'courierService.integrationAccount')->findOrFail($id)));
    }

    private static function order(string $token, callable $work)
    {
        [$tenant, $id] = PublicLink::open('cod', $token) ?? throw Problem::notFound('Order');

        return Tenancy::run($tenant, function () use ($id, $work) {
            $o = Order::with('orderItems', 'orderAddresses')->findOrFail($id);

            return $work($o, CodConfirmation::where('order_id', $id)->firstOrFail());
        });
    }

    /** The page where a buyer confirms a cash order. It shows the city only, because a link can be passed on. */
    public function cod(string $token)
    {
        return self::order($token, fn (Order $o, CodConfirmation $c) => response()->json(['shop' => Tenant::find(Tenancy::require())->name, 'support' => Settings::get('brand'), 'order_number' => $o->order_number, 'currency' => $o->currency, 'cod_amount_minor' => $o->cod_amount_minor,
            'city' => $o->orderAddresses->firstWhere('type', 'shipping')?->city, 'items' => $o->orderItems->map(fn ($i) => $i->only('name', 'quantity')), 'status' => $c->status, 'open' => $o->status === 'on_hold' && in_array($c->status, ['waiting', 'no_answer'], true), 'cancelled' => $o->status === 'cancelled']));
    }

    public function answerCod(Request $r, string $token)
    {
        $yes = $r->validate(['answer' => 'required|in:yes,no'])['answer'] === 'yes';
        self::order($token, fn (Order $o) => CodConfirm::answer($o, $yes, 'buyer'));

        return $this->cod($token);
    }

    public function show(string $token)
    {
        return self::in($token, function (Shipment $s) {
            $to = $s->order->orderAddresses->firstWhere('type', 'shipping');
            $case = NdrCase::where('shipment_id', $s->id)->whereIn('status', ['open', 'awaiting_customer', 'action_sent'])->first();

            return response()->json(['shop' => Tenant::find(Tenancy::require())->name, 'support' => Settings::get('brand'), 'order_number' => $s->order->order_number, 'status' => $s->status, 'is_test' => $s->is_test, 'courier' => $s->courierService?->courier?->name ?? $s->courierService?->integrationAccount?->label,
                'awb' => Awb::where('shipment_id', $s->id)->where('is_primary', true)->value('awb_number'), 'promised_delivery_on' => $s->promised_delivery_on?->toDateString(), 'delivered_at' => $s->delivered_at, 'cod_amount_minor' => $s->status === 'delivered' ? 0 : $s->cod_amount_minor, 'city' => $to?->city,
                'events' => $s->trackingEvents()->orderByDesc('occurred_at')->limit(50)->get()->map(fn ($e) => $e->only('canonical_status', 'provider_status', 'location', 'occurred_at')),
                'ask' => $case ? ['reason' => $case->reason, 'waiting' => NdrAction::where('ndr_case_id', $case->id)->where('requested_by', 'customer')->where('status', 'queued')->exists()] : null]);
        });
    }

    /** What a buyer asks for after a failed delivery. The seller sees it and sends it to the courier. */
    public function ask(Request $r, string $token)
    {
        $d = $r->validate(['action' => 'required|in:reattempt,reschedule,update_address,update_phone', 'reschedule_on' => 'nullable|date_format:Y-m-d|after:today|before:+15 days', 'address' => 'nullable|array', 'address.line1' => 'required_with:address|string|max:300', 'address.landmark' => 'nullable|string|max:200', 'phone' => 'nullable|string|max:20', 'note' => 'nullable|string|max:300']);

        return self::in($token, function (Shipment $s) use ($d) {
            $c = NdrCase::where('shipment_id', $s->id)->whereIn('status', ['open', 'awaiting_customer'])->first() ?? throw Problem::conflict('nothing_open', 'This delivery needs no answer from you right now.');
            if (NdrAction::where('ndr_case_id', $c->id)->where('requested_by', 'customer')->where('status', 'queued')->exists()) {
                throw Problem::conflict('already_asked', 'The shop already has your request.');
            }
            NdrService::act($c, $d, 'customer');

            return response()->json(['ok' => true], 201);
        });
    }
}
