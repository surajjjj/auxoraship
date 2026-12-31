<!doctype html><html><head><meta charset="utf-8"><style>
@page{margin:10px 12px}*{box-sizing:border-box}body{font-family:DejaVu Sans,sans-serif;font-size:8.5px;color:#000;margin:0}
.p{page-break-after:always;border:1.2px solid #000}.p:last-child{page-break-after:auto}table{width:100%;border-collapse:collapse}td{vertical-align:top;padding:4px 6px}
.r td{border-top:1px solid #000}.b{font-weight:bold}.big{font-size:14px;font-weight:bold}.c{text-align:center}.right{text-align:right}.small{font-size:7px}.test{background:#000;color:#fff;font-weight:bold;text-align:center;padding:3px;font-size:9px}
</style></head><body>
@foreach($boxes as $k => $box)
@php($awb = $awbs[$k]->awb_number ?? $awbs[0]->awb_number)
<div class="p">
@if($s->is_test)<div class="test">TEST LABEL. DO NOT SHIP. NO COURIER WAS CONTACTED.</div>@endif
<table><tr><td class="b" style="font-size:11px">{{ $svc->courier?->name ?? $svc->name }}<div class="small" style="font-weight:normal">{{ $svc->name }}</div></td><td class="right"><span class="big">{{ $s->payment_method === 'cod' ? 'COD' : 'PREPAID' }}</span>@if($s->cod_amount_minor > 0)<div class="b">Collect ₹{{ number_format($s->cod_amount_minor / 100, 2) }}</div>@endif</td></tr></table>
<table class="r"><tr><td class="c" style="padding-top:7px"><img src="{{ \App\Modules\Shipments\Documents::barcode($awb) }}" style="height:46px;max-width:230px"><div class="b" style="font-size:11px;letter-spacing:1px">{{ $awb }}</div></td></tr></table>
<table class="r"><tr><td><span class="small">DELIVER TO</span><div class="b" style="font-size:10px">{{ $to->name }}</div>{{ $to->line1 }}@if($to->line2), {{ $to->line2 }}@endif @if($to->landmark)<br>Near {{ $to->landmark }}@endif<br>{{ $to->city }}, {{ $to->state }}<div class="big">{{ $to->postal_code }}</div>Phone {{ \App\Support\Phone::local($to->phone_e164) }}</td></tr></table>
<table class="r"><tr><td style="width:62%"><span class="small">ITEMS</span><br>@foreach($box->shipmentItems->take(4) as $i){{ \Illuminate\Support\Str::limit($i->orderItem->name, 42) }} x {{ $i->quantity }}@if($i->orderItem->sku) ({{ $i->orderItem->sku->code }})@endif<br>@endforeach @if($box->shipmentItems->count() > 4)and {{ $box->shipmentItems->count() - 4 }} more @endif</td>
<td>Order {{ $o->order_number }}<br>Box {{ $k + 1 }} of {{ count($boxes) }}<br>{{ number_format($box->weight_g / 1000, 2) }} kg<br>{{ $box->length_mm / 10 }} x {{ $box->width_mm / 10 }} x {{ $box->height_mm / 10 }} cm<br>Value ₹{{ number_format($s->declared_value_minor / 100, 2) }}</td></tr></table>
<table class="r"><tr><td><span class="small">RETURN TO</span><br><b>{{ $t->legal_name ?: $t->name }}</b>, {{ $w->line1 }}@if($w->line2), {{ $w->line2 }}@endif, {{ $w->city }}, {{ $w->state }} {{ $w->postal_code }}. Phone {{ \App\Support\Phone::local($w->phone) }}@if($w->gstin || $t->gstin)<br>GSTIN {{ $w->gstin ?: $t->gstin }}@endif @if($s->eway_bill_number)<br>E-way bill {{ $s->eway_bill_number }}@endif</td>
<td class="c" style="width:38%"><img src="{{ \App\Modules\Shipments\Documents::barcode($box->barcode, 40) }}" style="height:24px;max-width:100px"><div class="small">{{ $box->barcode }}</div></td></tr></table>
</div>
@endforeach
</body></html>
