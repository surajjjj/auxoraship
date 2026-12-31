<?php

namespace App\Modules\Orders\Http;

use App\Models\Customer;
use App\Models\Order;
use App\Models\SalesChannel;
use App\Models\Warehouse;
use App\Modules\Orders\CodConfirm;
use App\Modules\Orders\OrderIngestor;
use App\Modules\Orders\OrderService;
use App\Modules\Orders\OrderView;
use App\Modules\Shipments\ShipmentService;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Listing;
use App\Support\Phone;
use App\Support\Problem;
use App\Support\Scope;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OrderController
{
    public function index(Request $r)
    {
        $q = Scope::orders()->with(OrderView::WITH);
        Listing::filter($r, $q, ['status', 'sales_channel_id', 'payment_method', 'fulfillment_status', 'warehouse_id']);
        Listing::dates($r, $q, 'placed_at', 'placed');
        if ($s = trim((string) $r->query('q'))) {
            $phone = Phone::e164($s);
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($x) => $x->where('order_number', 'ilike', $like)->orWhere('external_order_id', $s)->orWhereIn('id', DB::table('order_addresses')->where('type', 'shipping')->where('tenant_id', Tenancy::require())
                ->where(fn ($y) => $y->where('name', 'ilike', $like)->orWhere('postal_code', $s)->when($phone, fn ($z) => $z->orWhere('phone_e164', $phone)))->select('order_id'))
                ->orWhereIn('id', DB::table('awbs')->join('shipments', 'shipments.id', '=', 'awbs.shipment_id')->where('awbs.awb_number', $s)->where('awbs.tenant_id', Tenancy::require())->select('shipments.order_id')));
        }
        if ($tag = $r->query('tag')) {
            $q->whereRaw('? = any(tags)', [$tag]);
        }
        if ($k = $r->query('risk')) {
            $q->whereRaw("(select p.label from ai_predictions p where p.subject_id = orders.id and p.type = 'rto_risk' order by p.created_at desc limit 1) = ?", [$k]);
        }

        return Listing::page($r, $q, OrderView::brief(...), ['placed_at' => 'placed_at', 'created_at' => 'created_at', 'total' => 'total_minor'], '-placed_at');
    }

    public function counts()
    {
        return response()->json(Scope::orders()->toBase()->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status'));
    }

    public function show(string $id)
    {
        return response()->json(OrderView::full(Scope::orders()->findOrFail($id)));
    }

    public function store(Request $r)
    {
        if (Scope::sandbox()) {
            $r->merge(['sales_channel_id' => Scope::sandboxChannel()->id]);
        }
        $d = $r->validate(OrderIngestor::RULES + ['sales_channel_id' => 'nullable|uuid']);
        $type = Actor::current()->type === 'api_client' ? 'api' : 'manual';
        $c = isset($d['sales_channel_id']) ? SalesChannel::whereIn('type', ['api', 'manual', 'file'])->find($d['sales_channel_id']) : SalesChannel::where('type', $type)->where('name', '!=', Scope::SANDBOX)->orderBy('created_at')->first();
        if (! $c) {
            throw Problem::invalid('sales_channel_id', 'Orders for this channel come from the store itself. Use an API or manual channel.');
        }
        if (isset($d['warehouse_id'])) {
            Warehouse::findOrFail($d['warehouse_id']);
        }
        // The same external_order_id updates the order, so sending it twice never makes two orders.
        $x = OrderIngestor::ingest($c, $d, $type);

        return response()->json(OrderView::full($x['order']), $x['result'] === 'created' ? 201 : 200);
    }

    public function update(Request $r, string $id)
    {
        $o = Scope::orders()->findOrFail($id);
        $d = $r->validate(['shipping_address' => 'sometimes|array', 'shipping_address.name' => 'sometimes|required|string|max:200', 'shipping_address.phone' => 'nullable|string|max:30', 'shipping_address.line1' => 'sometimes|required|string|max:500', 'shipping_address.line2' => 'nullable|string|max:500', 'shipping_address.landmark' => 'nullable|string|max:200',
            'shipping_address.city' => 'nullable|string|max:120', 'shipping_address.state' => 'nullable|string|max:120', 'shipping_address.postal_code' => 'nullable|string|max:20', 'shipping_address.country' => 'sometimes|required|string|size:2',
            'warehouse_id' => 'sometimes|required|uuid', 'tags' => 'sometimes|array|max:50', 'tags.*' => 'string|max:60', 'notes' => 'nullable|string|max:2000', 'cod_amount_minor' => 'sometimes|required|integer|min:0', 'buyer_gstin' => ['nullable', 'regex:'.OrderIngestor::GSTIN],
            'package' => 'sometimes|nullable|array:weight_g,length_mm,width_mm,height_mm'] + self::box('package') + [
                'customs' => 'sometimes|nullable|array:purpose,terms,description', 'customs.purpose' => 'nullable|in:sale,gift,sample,return,repair', 'customs.terms' => 'nullable|in:DAP,DDP', 'customs.description' => 'nullable|string|max:100']);
        if (isset($d['warehouse_id'])) {
            Scope::warehouse($d['warehouse_id']);
        }
        if (! empty($d['package'])) {
            $d['package'] = array_filter($d['package']) + self::plain($o);
        }
        OrderService::update($o, $d);

        return $this->show($id);
    }

    public function cancel(Request $r, string $id)
    {
        OrderService::cancel(Scope::orders()->findOrFail($id), $r->input('reason') ?: 'No reason given', Actor::current()->type);

        return $this->show($id);
    }

    public function hold(Request $r, string $id)
    {
        $d = $r->validate(['reason' => 'required|string|max:300']);
        OrderService::hold(Scope::orders()->findOrFail($id), $d['reason']);

        return $this->show($id);
    }

    public function release(string $id)
    {
        OrderService::release(Scope::orders()->findOrFail($id));

        return $this->show($id);
    }

    /** Send the question again, or write down what the buyer said on the phone. */
    public function codConfirmation(Request $r, string $id)
    {
        $do = $r->validate(['action' => 'required|in:send,yes,no'])['action'];
        $o = Scope::orders()->findOrFail($id);
        if ($do !== 'send') {
            CodConfirm::answer($o, $do === 'yes', 'team');
        } elseif (! array_filter($sent = CodConfirm::send($o), fn ($n) => $n->status === 'queued')) {
            throw Problem::conflict('not_sent', ($sent ? $sent[0]->error : 'No way to send is switched on.').' Copy the link and send it yourself.');
        }

        return $this->show($id);
    }

    public function bulk(Request $r)
    {
        $d = $r->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'uuid', 'action' => 'required|in:hold,release,cancel,tag,warehouse,package', 'value' => 'nullable|string|max:300', 'package' => 'required_if:action,package|array:weight_g,length_mm,width_mm,height_mm'] + self::box('package'));
        $out = [];
        foreach ($d['ids'] as $id) {
            try {
                $o = Scope::orders()->findOrFail($id);
                match ($d['action']) {
                    'hold' => OrderService::hold($o, $d['value'] ?? 'Put on hold in bulk'), 'release' => OrderService::release($o), 'cancel' => OrderService::cancel($o, $d['value'] ?? 'Cancelled in bulk'),
                    'tag' => OrderService::update($o, ['tags' => array_values(array_unique([...($o->tags ?? []), $d['value'] ?? throw Problem::invalid('value', 'Write a tag.')]))]), 'warehouse' => OrderService::update($o, ['warehouse_id' => $d['value'] ?? throw Problem::invalid('value', 'Choose a warehouse.')]),
                    'package' => OrderService::update($o, ['package' => array_filter($d['package']) + ($o->package ?? []) + self::plain($o)]),
                };
                $out[] = ['id' => $id, 'reference' => $o->order_number, 'status' => 'ok'];
            } catch (Problem $e) {
                $out[] = ['id' => $id, 'reference' => isset($o) ? $o->order_number : $id, 'status' => 'failed', 'error' => $e->getMessage()];
            }
        }

        return response()->json(['succeeded' => count(array_filter($out, fn ($x) => $x['status'] === 'ok')), 'failed' => count(array_filter($out, fn ($x) => $x['status'] !== 'ok')), 'results' => $out]);
    }

    /** Weight and size, for one order or for many. In bulk, a value that is left out stays as it is on each order. */
    private static function box(string $at): array
    {
        return ["$at.weight_g" => 'nullable|integer|min:1|max:1000000', "$at.length_mm" => 'nullable|integer|min:1|max:5000', "$at.width_mm" => 'nullable|integer|min:1|max:5000', "$at.height_mm" => 'nullable|integer|min:1|max:5000'];
    }

    private static function plain(Order $o): array
    {
        $b = OrderView::brief($o)['box'] ?? throw Problem::conflict('no_items', 'This order has no items left.');

        return array_intersect_key($b, array_flip(['weight_g', 'length_mm', 'width_mm', 'height_mm']));
    }

    /** What the booking screen starts with. */
    public function plan(string $id)
    {
        $o = Scope::orders()->findOrFail($id);

        return response()->json(['left' => ShipmentService::left($o), 'packages' => ShipmentService::defaultPackages($o)]);
    }

    public function channels()
    {
        return response()->json(['data' => SalesChannel::orderBy('name')->get()->map(fn ($c) => $c->only('id', 'name', 'type', 'is_active', 'default_warehouse_id', 'integration_account_id', 'import_from'))]);
    }

    public function updateChannel(Request $r, string $id)
    {
        $d = $r->validate(['name' => 'sometimes|required|string|max:120', 'default_warehouse_id' => 'nullable|uuid', 'import_from' => 'nullable|date']);
        $c = SalesChannel::findOrFail($id);
        $c->fill($d);
        Audit::save('channel.updated', $c);

        return response()->json($c);
    }

    public function customers(Request $r)
    {
        $q = Customer::query();
        if ($s = trim((string) $r->query('q'))) {
            $p = Phone::e164($s);
            $q->where(fn ($x) => $x->where('name', 'ilike', '%'.addcslashes($s, '%_\\').'%')->when($p, fn ($y) => $y->orWhere('phone_hash', '\\x'.bin2hex(Phone::hash($p)))));
        }

        return Listing::page($r, $q, fn ($c) => $c->only('id', 'name', 'email', 'order_count', 'rto_count', 'is_blocked', 'created_at') + ['phone' => Phone::mask($c->phone_e164)], ['created_at' => 'created_at', 'rto' => 'rto_count', 'orders' => 'order_count']);
    }

    public function blockCustomer(Request $r, string $id)
    {
        $c = Customer::findOrFail($id);
        $c->is_blocked = $r->boolean('blocked');
        Audit::save('customer.blocked_changed', $c);

        return response()->json($c->only('id', 'is_blocked'));
    }
}
