<?php

namespace App\Modules\Inventory\Http;

use App\Models\Awb;
use App\Models\IntegrationAccount;
use App\Models\InventoryLevel;
use App\Models\InventoryMovement;
use App\Models\Location;
use App\Models\OrderItem;
use App\Models\Package;
use App\Models\PostalCode;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ScanEvent;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\Sku;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Models\WarehouseProviderLocation;
use App\Modules\Connectors\Accounts;
use App\Modules\Inventory\Stock;
use App\Modules\Shipments\ShipmentService;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Listing;
use App\Support\Phone;
use App\Support\Problem;
use App\Support\Scope;
use App\Support\Sequence;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InventoryController
{
    // ---- Products

    private static function product(Product $p): array
    {
        return $p->only('id', 'name', 'brand', 'category', 'hsn_code', 'tax_rate_bp', 'origin_country', 'customs_description', 'is_active', 'created_at') + ['skus' => $p->skus->map(fn ($s) => $s->only('id', 'code', 'barcode', 'weight_g', 'length_mm', 'width_mm', 'height_mm', 'cost_minor') + ['available' => Stock::available($s->id)])];
    }

    public function products(Request $r)
    {
        $q = Product::with('skus');
        if ($s = trim((string) $r->query('q'))) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($x) => $x->where('name', 'ilike', $like)->orWhereIn('id', Sku::where('code', 'ilike', $like)->orWhere('barcode', $s)->select('product_id')));
        }

        return Listing::page($r, $q, self::product(...), ['created_at' => 'created_at', 'name' => 'name']);
    }

    private const PRODUCT = ['name' => 'required|string|max:300', 'brand' => 'nullable|string|max:120', 'category' => 'nullable|string|max:120', 'hsn_code' => 'nullable|string|max:20', 'tax_rate_bp' => 'nullable|integer|min:0|max:5000', 'origin_country' => 'nullable|string|size:2|uppercase', 'customs_description' => 'nullable|string|max:100', 'is_active' => 'boolean', 'skus' => 'required|array|min:1|max:200',
        'skus.*.code' => 'required|string|max:120|distinct', 'skus.*.barcode' => 'nullable|string|max:120', 'skus.*.weight_g' => 'nullable|integer|min:1|max:1000000', 'skus.*.length_mm' => 'nullable|integer|min:1|max:100000', 'skus.*.width_mm' => 'nullable|integer|min:1|max:100000', 'skus.*.height_mm' => 'nullable|integer|min:1|max:100000', 'skus.*.cost_minor' => 'nullable|integer|min:0'];

    public function storeProduct(Request $r)
    {
        return response()->json(self::product($this->saveProduct(new Product, $r)), 201);
    }

    public function updateProduct(Request $r, string $id)
    {
        return response()->json(self::product($this->saveProduct(Product::findOrFail($id), $r)));
    }

    private function saveProduct(Product $p, Request $r): Product
    {
        $d = $r->validate(self::PRODUCT);

        return DB::transaction(function () use ($p, $d) {
            $p->fill(array_diff_key($d, ['skus' => 1]));
            Audit::save($p->exists ? 'product.updated' : 'product.created', $p);
            foreach ($d['skus'] as $k => $s) {
                $sku = Sku::firstOrNew(['code' => $s['code']]);
                if ($sku->exists && $sku->product_id !== $p->id) {
                    throw Problem::invalid("skus.$k.code", "SKU {$s['code']} belongs to another product.", 'duplicate');
                }
                $sku->fill($s + ['product_id' => $p->id])->save();
            }

            return $p->load('skus');
        });
    }

    // ---- Warehouses

    private const WAREHOUSE = ['code' => 'required|string|max:40|regex:/^[A-Za-z0-9_-]+$/', 'name' => 'required|string|max:120', 'contact_name' => 'required|string|max:120', 'phone' => 'required|string|max:20', 'line1' => 'required|string|max:300', 'line2' => 'nullable|string|max:300', 'city' => 'required|string|max:120', 'state' => 'required|string|max:120', 'postal_code' => 'required|string|max:12',
        'country' => 'string|size:2', 'gstin' => ['nullable', 'regex:/^\d{2}[A-Z]{5}\d{4}[A-Z][A-Z\d]Z[A-Z\d]$/'], 'cutoff_time' => 'nullable|date_format:H:i', 'is_active' => 'boolean'];

    private static function wh(Warehouse $w): array
    {
        return $w->only('id', 'code', 'name', 'contact_name', 'phone', 'line1', 'line2', 'city', 'state', 'postal_code', 'country', 'gstin', 'cutoff_time', 'is_active') + [
            'couriers' => WarehouseProviderLocation::where('warehouse_id', $w->id)->with('integrationAccount')->get()->filter(fn ($l) => $l->integrationAccount->status !== 'revoked')->map(fn ($l) => ['id' => $l->id, 'account' => $l->integrationAccount->label, 'integration_account_id' => $l->integration_account_id, 'name' => $l->provider_location_id, 'status' => $l->status])->values()];
    }

    public function warehouses(Request $r)
    {
        $scope = Actor::current()->warehouseScope;

        return Listing::page($r, Warehouse::when($scope, fn ($q) => $q->whereIn('id', $scope)), self::wh(...), ['created_at' => 'created_at', 'name' => 'name'], 'created_at');
    }

    public function storeWarehouse(Request $r)
    {
        return $this->saveWarehouse(new Warehouse, $r, 201);
    }

    public function updateWarehouse(Request $r, string $id)
    {
        return $this->saveWarehouse(Warehouse::findOrFail($id), $r, 200);
    }

    private function saveWarehouse(Warehouse $w, Request $r, int $status)
    {
        $d = $r->validate(self::WAREHOUSE);
        $d['country'] = strtoupper($d['country'] ?? 'IN');
        if (! ($d['phone'] = Phone::e164($d['phone'], $d['country']))) {
            throw Problem::invalid('phone', 'This phone number is not valid.');
        }
        if ($d['country'] === 'IN' && ! PostalCode::where('country', 'IN')->where('code', $d['postal_code'])->exists()) {
            throw Problem::invalid('postal_code', 'This pincode is not in the India Post list.');
        }
        $moved = $w->exists && $w->fill($d)->isDirty(['line1', 'line2', 'city', 'state', 'postal_code', 'phone', 'contact_name']);
        $w->fill($d);
        $new = ! $w->exists;
        Audit::save($new ? 'warehouse.created' : 'warehouse.updated', $w);
        Stock::defaultLocation($w->id);
        if ($new || $moved) {
            foreach (IntegrationAccount::where('kind', 'courier')->where('status', 'active')->get() as $a) {
                Accounts::registerWarehouse($a, $w->refresh());
            }
        }

        return response()->json(self::wh($w->refresh()), $status);
    }

    /** For a warehouse that is already known to the courier under its own name. */
    public function linkWarehouse(Request $r, string $id)
    {
        $d = $r->validate(['integration_account_id' => 'required|uuid', 'name' => 'nullable|string|max:120']);
        $w = Warehouse::findOrFail($id);
        $a = IntegrationAccount::where('kind', 'courier')->where('status', 'active')->findOrFail($d['integration_account_id']);
        if (! empty($d['name'])) {
            WarehouseProviderLocation::updateOrCreate(['warehouse_id' => $w->id, 'integration_account_id' => $a->id], ['provider_location_id' => $d['name'], 'status' => 'verified', 'verified_at' => now()]);
            Audit::log('warehouse.linked', $w, null, ['account' => $a->label, 'name' => $d['name']]);
        } else {
            $x = Accounts::registerWarehouse($a, $w);
            if (! $x->isOk()) {
                throw Problem::conflict('not_registered', "{$a->label}: {$x->message}");
            }
        }

        return response()->json(self::wh($w));
    }

    public function locations(string $id)
    {
        return response()->json(['data' => Location::where('warehouse_id', $id)->orderBy('code')->get()->map(fn ($l) => $l->only('id', 'code', 'type', 'barcode', 'is_pickable', 'parent_id'))]);
    }

    public function storeLocation(Request $r, string $id)
    {
        $d = $r->validate(['code' => 'required|string|max:60', 'type' => 'required|in:zone,rack,bin,staging,quarantine', 'barcode' => 'nullable|string|max:120', 'parent_id' => 'nullable|uuid']);
        $l = new Location($d + ['warehouse_id' => Warehouse::findOrFail($id)->id, 'is_pickable' => in_array($d['type'], ['rack', 'bin'], true)]);
        Audit::save('location.created', $l);

        return response()->json($l, 201);
    }

    // ---- Stock

    private static function level(InventoryLevel $v): array
    {
        return $v->only('id', 'sku_id', 'warehouse_id', 'location_id', 'on_hand', 'reserved', 'damaged') + ['sku_code' => $v->sku->code, 'product_name' => $v->sku->product->name, 'warehouse_code' => $v->warehouse->code, 'location_code' => $v->location->code, 'available' => $v->on_hand - $v->reserved];
    }

    public function inventory(Request $r)
    {
        $scope = Actor::current()->warehouseScope;
        $q = InventoryLevel::with('sku.product', 'warehouse', 'location')->when($scope, fn ($x) => $x->whereIn('warehouse_id', $scope));
        Listing::filter($r, $q, ['warehouse_id']);
        if ($s = $r->query('sku')) {
            $q->whereIn('sku_id', Sku::where('code', 'ilike', '%'.addcslashes($s, '%_\\').'%')->select('id'));
        }
        if ($r->boolean('low')) {
            $q->whereRaw('on_hand - reserved <= ?', [(int) Settings::get('low_stock_at')]);
        }

        return Listing::page($r, $q, self::level(...), ['created_at' => 'created_at', 'on_hand' => 'on_hand']);
    }

    public function adjust(Request $r)
    {
        $d = $r->validate(['sku_id' => 'required_without:sku|uuid', 'sku' => 'nullable|string', 'location_id' => 'required_without:warehouse_id|uuid', 'warehouse_id' => 'nullable|uuid', 'quantity' => 'required|integer|not_in:0|between:-1000000,1000000', 'reason' => 'required|in:receipt,adjustment,damage', 'note' => 'nullable|string|max:300']);
        $sku = isset($d['sku_id']) ? Sku::findOrFail($d['sku_id']) : Sku::where('code', $d['sku'])->firstOrFail();
        $l = isset($d['location_id']) ? Location::findOrFail($d['location_id']) : Stock::warehouseLocation($d['warehouse_id'], null);
        Scope::warehouse($l->warehouse_id);
        if ($d['reason'] === 'receipt' && $d['quantity'] < 0) {
            throw Problem::invalid('quantity', 'A receipt adds stock. Use a positive number.');
        }
        $v = Stock::move($sku, $l, $d['quantity'], $d['reason'], 'manual', null);
        Audit::log('inventory.adjusted', $v, null, ['sku' => $sku->code, 'quantity' => $d['quantity'], 'reason' => $d['reason'], 'note' => $d['note'] ?? null]);

        return response()->json(self::level($v->load('sku.product', 'warehouse', 'location')), 201);
    }

    public function movements(Request $r)
    {
        $q = InventoryMovement::with('sku', 'location.warehouse');
        Listing::filter($r, $q, ['sku_id', 'location_id', 'reason']);

        return Listing::page($r, $q, fn ($m) => $m->only('id', 'quantity', 'reason', 'reference_type', 'reference_id', 'created_at') + ['sku' => $m->sku->code, 'location' => $m->location->warehouse->code.' / '.$m->location->code]);
    }

    // ---- Transfers

    private static function transfer(StockTransfer $t): array
    {
        return $t->only('id', 'number', 'status', 'from_warehouse_id', 'to_warehouse_id', 'created_at') + ['items' => $t->stockTransferItems->map(fn ($i) => $i->only('id', 'sku_id', 'quantity', 'received_quantity') + ['sku' => $i->sku->code])];
    }

    public function transfers(Request $r)
    {
        return Listing::page($r, Listing::filter($r, StockTransfer::with('stockTransferItems.sku'), ['status']), self::transfer(...));
    }

    public function storeTransfer(Request $r)
    {
        $d = $r->validate(['from_warehouse_id' => 'required|uuid', 'to_warehouse_id' => 'required|uuid|different:from_warehouse_id', 'items' => 'required|array|min:1|max:500', 'items.*.sku_id' => 'required|uuid|distinct', 'items.*.quantity' => 'required|integer|min:1']);
        Scope::warehouse($d['from_warehouse_id']);
        $t = DB::transaction(function () use ($d) {
            $t = StockTransfer::create(['number' => Sequence::number('TRF'), 'from_warehouse_id' => Warehouse::findOrFail($d['from_warehouse_id'])->id, 'to_warehouse_id' => Warehouse::findOrFail($d['to_warehouse_id'])->id]);
            foreach ($d['items'] as $i) {
                StockTransferItem::create(['stock_transfer_id' => $t->id, 'sku_id' => Sku::findOrFail($i['sku_id'])->id, 'quantity' => $i['quantity']]);
            }

            return $t;
        });

        return response()->json(self::transfer($t->refresh()->load('stockTransferItems.sku')), 201);
    }

    public function sendTransfer(string $id)
    {
        return $this->stepTransfer($id, 'draft', 'in_transit', function (StockTransfer $t) {
            foreach ($t->stockTransferItems as $i) {
                Stock::move($i->sku, Stock::defaultLocation($t->from_warehouse_id), -$i->quantity, 'transfer_out', 'stock_transfers', $t->id);
            }
        });
    }

    public function receiveTransfer(Request $r, string $id)
    {
        $got = $r->validate(['received' => 'nullable|array', 'received.*' => 'integer|min:0'])['received'] ?? [];

        return $this->stepTransfer($id, 'in_transit', 'received', function (StockTransfer $t) use ($got) {
            foreach ($t->stockTransferItems as $i) {
                $n = min($i->quantity, $got[$i->id] ?? $i->quantity);
                $i->update(['received_quantity' => $n]);
                if ($n) {
                    Stock::move($i->sku, Stock::defaultLocation($t->to_warehouse_id), $n, 'transfer_in', 'stock_transfers', $t->id);
                }
            }
        });
    }

    public function cancelTransfer(string $id)
    {
        return $this->stepTransfer($id, 'draft', 'cancelled', fn () => null);
    }

    private function stepTransfer(string $id, string $from, string $to, callable $work)
    {
        return DB::transaction(function () use ($id, $from, $to, $work) {
            $t = StockTransfer::where('id', $id)->lockForUpdate()->firstOrFail();
            if ($t->status !== $from) {
                throw Problem::conflict('wrong_step', "This transfer is already {$t->status}.");
            }
            $work($t->load('stockTransferItems.sku'));
            $t->update(['status' => $to]);
            Audit::log("transfer.$to", $t);

            return response()->json(self::transfer($t->load('stockTransferItems.sku')));
        });
    }

    // ---- Suppliers

    public function vendors(Request $r)
    {
        return Listing::page($r, Vendor::query());
    }

    public function storeVendor(Request $r)
    {
        $v = new Vendor($r->validate(['code' => 'required|string|max:40', 'name' => 'required|string|max:200', 'gstin' => 'nullable|string|max:15', 'phone' => 'nullable|string|max:20', 'email' => 'nullable|email']));
        Audit::save('vendor.created', $v);

        return response()->json($v, 201);
    }

    private static function po(PurchaseOrder $p): array
    {
        return $p->only('id', 'number', 'status', 'expected_on', 'vendor_id', 'warehouse_id', 'created_at') + ['vendor' => $p->vendor->name, 'items' => $p->purchaseOrderItems->map(fn ($i) => $i->only('id', 'sku_id', 'quantity', 'received_quantity', 'unit_cost_minor') + ['sku' => $i->sku->code])];
    }

    public function purchaseOrders(Request $r)
    {
        return Listing::page($r, PurchaseOrder::with('vendor', 'purchaseOrderItems.sku'), self::po(...));
    }

    public function storePurchaseOrder(Request $r)
    {
        $d = $r->validate(['vendor_id' => 'required|uuid', 'warehouse_id' => 'required|uuid', 'expected_on' => 'nullable|date', 'items' => 'required|array|min:1', 'items.*.sku_id' => 'required|uuid|distinct', 'items.*.quantity' => 'required|integer|min:1', 'items.*.unit_cost_minor' => 'required|integer|min:0']);
        $p = DB::transaction(function () use ($d) {
            $p = PurchaseOrder::create(['number' => Sequence::number('PO'), 'vendor_id' => Vendor::findOrFail($d['vendor_id'])->id, 'warehouse_id' => Warehouse::findOrFail($d['warehouse_id'])->id, 'expected_on' => $d['expected_on'] ?? null, 'status' => 'sent']);
            foreach ($d['items'] as $i) {
                PurchaseOrderItem::create(['purchase_order_id' => $p->id] + $i);
            }

            return $p;
        });

        return response()->json(self::po($p->load('vendor', 'purchaseOrderItems.sku')), 201);
    }

    public function receivePurchaseOrder(Request $r, string $id)
    {
        $d = $r->validate(['items' => 'required|array|min:1', 'items.*.id' => 'required|uuid|distinct', 'items.*.quantity' => 'required|integer|min:1']);

        return DB::transaction(function () use ($d, $id) {
            $p = PurchaseOrder::where('id', $id)->lockForUpdate()->firstOrFail();
            if (! in_array($p->status, ['sent', 'partial'], true)) {
                throw Problem::conflict('wrong_step', "This purchase order is {$p->status}.");
            }
            foreach ($d['items'] as $k => $x) {
                $i = PurchaseOrderItem::where('purchase_order_id', $p->id)->with('sku')->findOrFail($x['id']);
                if ($x['quantity'] > $i->quantity - $i->received_quantity) {
                    throw Problem::invalid("items.$k.quantity", 'Only '.($i->quantity - $i->received_quantity).' pieces are still expected.');
                }
                $i->update(['received_quantity' => $i->received_quantity + $x['quantity']]);
                Stock::move($i->sku, Stock::defaultLocation($p->warehouse_id), $x['quantity'], 'receipt', 'purchase_orders', $p->id);
            }
            $p->update(['status' => PurchaseOrderItem::where('purchase_order_id', $p->id)->whereColumn('received_quantity', '<', 'quantity')->exists() ? 'partial' : 'received']);
            Audit::log('purchase_order.received', $p, null, $d);

            return response()->json(self::po($p->load('vendor', 'purchaseOrderItems.sku')));
        });
    }

    // ---- Scanning

    /**
     * pack: scan a box label, then its items. dispatch: scan the AWB or box label as the rider takes it.
     * The answer is saved whatever it is, so mistakes can be traced.
     */
    public function scan(Request $r)
    {
        $d = $r->validate(['warehouse_id' => 'required|uuid', 'stage' => 'required|in:receive,pick,pack,dispatch,return', 'barcode' => 'required|string|max:120', 'package_id' => 'nullable|uuid']);
        Scope::warehouse($d['warehouse_id']);
        $code = trim($d['barcode']);
        $box = Package::where('barcode', $code)->first() ?? Package::whereIn('id', Awb::where('awb_number', $code)->where('status', 'assigned')->select('package_id'))->first();
        [$result, $message, $package] = match ($d['stage']) {
            'pack' => $this->pack($code, $box, $d['package_id'] ?? null), 'dispatch' => $this->dispatchBox($box, $d['warehouse_id']), default => $this->look($code, $box)
        };
        ScanEvent::create(['warehouse_id' => $d['warehouse_id'], 'stage' => $d['stage'], 'barcode' => $code, 'result' => $result, 'package_id' => $package?->id, 'user_id' => Actor::current()->userId()]);

        return response()->json(['result' => $result, 'message' => $message, 'package_id' => $package?->id, 'package' => $package ? $this->contents($package) : null]);
    }

    private function contents(Package $p): array
    {
        $s = Shipment::find($p->shipment_id);
        $scanned = ScanEvent::where('package_id', $p->id)->where('stage', 'pack')->where('result', 'match')->pluck('barcode')->countBy();

        return $p->only('id', 'sequence', 'barcode', 'packed_at', 'dispatched_at') + ['shipment_id' => $s->id, 'shipment_number' => $s->number, 'status' => $s->status, 'items' => ShipmentItem::where('package_id', $p->id)->with('orderItem.sku')->get()->map(function ($i) use ($scanned) {
            $k = $i->orderItem->sku;

            return ['name' => $i->orderItem->name, 'sku' => $k?->code, 'quantity' => $i->quantity, 'scanned' => $k ? min($i->quantity, ($scanned[$k->barcode] ?? 0) + ($k->code !== $k->barcode ? ($scanned[$k->code] ?? 0) : 0)) : 0];
        })];
    }

    private function pack(string $code, ?Package $box, ?string $open): array
    {
        if ($box) {
            return in_array(Shipment::find($box->shipment_id)->status, ['cancelled', 'cancel_requested'], true) ? ['mismatch', 'This shipment is cancelled. Do not pack it.', $box] : ['match', 'Now scan the items for this box.', $box];
        }
        $sku = Sku::where('barcode', $code)->first() ?? Sku::where('code', $code)->first();
        if (! $sku) {
            return ['unknown', 'This barcode is not known.', null];
        }
        if (! $open) {
            return ['mismatch', 'Scan the box label first.', null];
        }
        $p = Package::findOrFail($open);
        $need = (int) ShipmentItem::where('package_id', $p->id)->whereIn('order_item_id', OrderItem::where('sku_id', $sku->id)->select('id'))->sum('quantity');
        if (! $need) {
            return ['mismatch', "{$sku->code} does not belong in this box.", $p];
        }
        $have = ScanEvent::where('package_id', $p->id)->where('stage', 'pack')->where('result', 'match')->whereIn('barcode', array_filter([$sku->code, $sku->barcode]))->count();
        if ($have >= $need) {
            return ['duplicate', "All $need pieces of {$sku->code} are already in this box.", $p];
        }

        return ['match', "{$sku->code}: ".($have + 1)." of $need.", $p];
    }

    private function dispatchBox(?Package $box, string $warehouse): array
    {
        if (! $box) {
            return ['unknown', 'No box has this barcode.', null];
        }
        $s = Shipment::findOrFail($box->shipment_id);

        return match (true) {
            $s->warehouse_id !== $warehouse => ['mismatch', 'This box belongs to another warehouse.', $box],
            in_array($s->status, ['cancelled', 'cancel_requested'], true) => ['mismatch', 'This shipment is cancelled. Do not hand it over.', $box],
            ! $s->provider_confirmed_at => ['mismatch', 'No courier has confirmed this shipment yet.', $box],
            $box->dispatched_at !== null => ['duplicate', 'This box was already scanned out.', $box],
            default => $this->out($box, $s),
        };
    }

    private function out(Package $box, Shipment $s): array
    {
        // Stock goes down when the whole shipment leaves; a single box is only marked.
        if (Package::where('shipment_id', $s->id)->whereNull('dispatched_at')->count() === 1) {
            ShipmentService::dispatched($s);
        } else {
            $box->update(['dispatched_at' => now()]);
            foreach (ShipmentItem::where('package_id', $box->id)->get() as $i) {
                $s->is_test || Stock::consume($i->order_item_id, $i->quantity, $s->id);
            }
        }

        return ['match', "{$s->number} box {$box->sequence} is on its way.", $box->refresh()];
    }

    private function look(string $code, ?Package $box): array
    {
        if ($box) {
            return ['match', 'Box of '.Shipment::find($box->shipment_id)->number.'.', $box];
        }
        $sku = Sku::where('barcode', $code)->orWhere('code', $code)->first();

        return $sku ? ['match', "{$sku->code}, ".Stock::available($sku->id).' free.', null] : ['unknown', 'This barcode is not known.', null];
    }

    public function packed(Request $r, string $id)
    {
        $p = Package::findOrFail($id);
        $c = $this->contents($p);
        $short = collect($c['items'])->filter(fn ($i) => $i['sku'] && $i['scanned'] < $i['quantity']);
        if ($short->isNotEmpty() && ! $r->boolean('without_scan')) {
            throw Problem::conflict('not_all_scanned', 'Not all pieces are scanned: '.$short->map(fn ($i) => "{$i['sku']} {$i['scanned']}/{$i['quantity']}")->implode(', ').'.');
        }
        $p->update(['packed_at' => now(), 'packed_by' => Actor::current()->userId()]);
        Audit::log('package.packed', $p, null, ['without_scan' => $short->isNotEmpty()]);

        return response()->json($this->contents($p));
    }

    public function pincode(string $code)
    {
        $p = PostalCode::where('country', 'IN')->where('code', $code)->first() ?? throw Problem::notFound('Pincode');

        return response()->json($p->only('code', 'city', 'district', 'state', 'is_metro', 'is_remote'));
    }
}
