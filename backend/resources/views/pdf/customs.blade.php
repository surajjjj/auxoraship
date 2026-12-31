@php($r = fn ($v) => number_format($v / 100, 2))
@php($sum = 0)
<!doctype html><html><head><meta charset="utf-8"><style>
@page{margin:30px 34px}body{font-family:DejaVu Sans,sans-serif;font-size:9px;color:#111;line-height:1.45}table{width:100%;border-collapse:collapse}.l th{text-align:left;border-bottom:1.5px solid #111;padding:5px}.l td{border-bottom:.5px solid #bbb;padding:5px;vertical-align:top}h1{font-size:17px;margin:0}.r,.l th.r{text-align:right}.n td{border:0;padding:0 0 12px;vertical-align:top}.t{background:#111;color:#fff;font-weight:bold;text-align:center;padding:4px;margin-bottom:10px}
</style></head><body>
@if($s->is_test)<div class="t">TEST. NO COURIER WAS CONTACTED.</div>@endif
<table class="n"><tr><td><h1>Commercial invoice</h1><b>{{ $c['company'] }}</b><br>{{ $w->line1 }}@if($w->line2), {{ $w->line2 }}@endif<br>{{ $w->city }}, {{ $w->state }} {{ $w->postal_code }}, INDIA<br>Phone {{ $w->phone }}@if($w->gstin ?: $t->gstin)<br>GSTIN {{ $w->gstin ?: $t->gstin }}@endif @if($c['iec'])<br>IEC {{ $c['iec'] }}@endif @if($c['lut'])<br>LUT {{ $c['lut'] }}@endif</td>
<td class="r">Number <b>{{ $number ?? $o->order_number }}</b><br>Date {{ now('Asia/Kolkata')->format('j M Y') }}<br>Order {{ $o->order_number }}<br>AWB {{ $awb }}<br>Reason for export: {{ ucfirst($c['purpose']) }}<br>Terms: {{ $c['terms'] }}<br>Currency: {{ $s->currency }}</td></tr>
<tr><td><b>Ship to</b><br>{{ $to->name }}<br>{{ $to->line1 }}@if($to->line2), {{ $to->line2 }}@endif<br>{{ $to->city }}, {{ $to->state }} {{ $to->postal_code }}<br><b>{{ $to->country }}</b><br>Phone {{ $to->phone_e164 }}</td><td class="r">{{ count($boxes) }} {{ count($boxes) === 1 ? 'box' : 'boxes' }}<br>Gross weight {{ number_format($boxes->sum('weight_g') / 1000, 3) }} kg @if($c['description'])<br>{{ $c['description'] }}@endif</td></tr></table>
<table class="l"><thead><tr><th>#</th><th>Goods</th><th>HS code</th><th>Made in</th><th class="r">Qty</th><th class="r">Each</th><th class="r">Total</th></tr></thead><tbody>
@foreach($items->values() as $k => $g)@php($i = $g[0]->orderItem)@php($n = $g->sum('quantity'))@php($v = intdiv(($i->total_minor - $i->tax_minor) * $n, $i->quantity))@php($sum += $v)<tr><td>{{ $k + 1 }}</td><td>{{ $i->sku?->product?->customs_description ?: $i->name }}</td><td>{{ $i->hsn_code }}</td><td>{{ $i->sku?->product?->origin_country ?: 'IN' }}</td><td class="r">{{ $n }}</td><td class="r">{{ $r($v / $n) }}</td><td class="r">{{ $r($v) }}</td></tr>@endforeach
</tbody></table>
<p class="r" style="font-size:11px"><b>Total {{ $s->currency }} {{ $r($sum) }}</b></p>
<p style="margin-top:24px">We declare that this invoice shows the true value of the goods and that all details are correct.</p>
<p style="margin-top:36px">Signature and stamp ______________________________ for {{ $c['company'] }}</p>
</body></html>
