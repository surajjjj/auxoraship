<?php

namespace App\Modules\Returns\Http;

use App\Models\Order;
use App\Models\ReturnRequest;
use App\Modules\Returns\ReturnService;
use App\Support\Actor;
use App\Support\Listing;
use App\Support\Scope;
use Illuminate\Http\Request;

final class ReturnController
{
    private const WITH = ['order.orderAddresses', 'returnItems.orderItem', 'returnItems.returnInspections'];

    private static function find(string $id): ReturnRequest
    {
        return ReturnRequest::whereIn('order_id', Scope::orders()->select('orders.id'))->findOrFail($id);
    }

    private static function out(ReturnRequest $r, int $status = 200)
    {
        return response()->json(ReturnService::present($r->refresh()->load(self::WITH), true), $status);
    }

    public function index(Request $r)
    {
        return Listing::page($r, Listing::filter($r, ReturnRequest::with(self::WITH)->whereIn('order_id', Scope::orders()->select('orders.id')), ['status', 'type', 'refund_status', 'order_id']), ReturnService::present(...));
    }

    public function show(string $id)
    {
        return self::out(self::find($id));
    }

    public function store(Request $r)
    {
        $d = $r->validate(['order_id' => 'required|uuid', 'type' => 'required|in:return,exchange', 'items' => 'required|array|min:1|max:100', 'items.*.order_item_id' => 'required|uuid|distinct', 'items.*.quantity' => 'required|integer|min:1', 'items.*.reason_code' => 'required|in:'.implode(',', array_keys(ReturnService::REASONS)), 'items.*.reason_text' => 'nullable|string|max:500']);

        return self::out(ReturnService::create(Scope::orders()->findOrFail($d['order_id']), $d), 201);
    }

    public function approve(Request $r, string $id)
    {
        $d = $r->validate(['book' => 'boolean', 'courier_service_id' => 'nullable|uuid', 'override_reason' => 'nullable|string|max:300']);

        return self::out(ReturnService::approve(self::find($id), $d['book'] ?? true, $d['courier_service_id'] ?? null, $d['override_reason'] ?? null), 202);
    }

    public function reject(Request $r, string $id)
    {
        $x = self::find($id);
        ReturnService::reject($x, $r->validate(['reason' => 'required|string|max:300'])['reason']);

        return self::out($x);
    }

    public function receive(string $id)
    {
        $x = self::find($id);
        ReturnService::receive($x);

        return self::out($x);
    }

    public function inspect(Request $r, string $id)
    {
        $d = $r->validate(['return_item_id' => 'required|uuid', 'result' => 'required|in:pass,fail,partial', 'disposition' => 'required|in:restock,repair,scrap,send_back', 'quantity' => 'required|integer|min:1', 'photo_keys' => 'nullable|array|max:10', 'photo_keys.*' => 'string|max:300', 'notes' => 'nullable|string|max:1000']);
        \App\Modules\Files\Http\FileController::own($d['photo_keys'] ?? []);

        return self::out(ReturnService::inspect(self::find($id), $d, Actor::current()->userId()), 201);
    }

    public function reasons()
    {
        return response()->json(ReturnService::REASONS);
    }
}
