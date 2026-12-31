<!doctype html><html><head><meta charset="utf-8"><style>
@page{margin:28px 30px}body{font-family:DejaVu Sans,sans-serif;font-size:9px;color:#111}table{width:100%;border-collapse:collapse}th{text-align:left;border-bottom:1.5px solid #111;padding:4px}td{border-bottom:.5px solid #bbb;padding:4px;vertical-align:top}h1{font-size:16px;margin:0 0 2px}.r{text-align:right}
</style></head><body>
<table style="margin-bottom:10px"><tr><td style="border:0;padding:0"><h1>Manifest {{ $m->number }}</h1>{{ $t->legal_name ?: $t->name }}<br>{{ $w->name }}, {{ $w->line1 }}, {{ $w->city }} {{ $w->postal_code }}</td><td style="border:0;padding:0" class="r"><b>{{ $a->label }}</b><br>{{ ($m->closed_at ?? now())->setTimezone('Asia/Kolkata')->format('j M Y, H:i') }}<br>{{ count($shipments) }} shipments, {{ $shipments->sum(fn ($s) => $s->packages->count()) }} boxes</td></tr></table>
<table><thead><tr><th>#</th><th>AWB</th><th>Order</th><th>Buyer</th><th>Pincode</th><th class="r">Boxes</th><th class="r">Weight</th><th class="r">COD</th></tr></thead><tbody>
@foreach($shipments as $n => $s)
@php($to = $s->order->orderAddresses->firstWhere('type', 'shipping'))
<tr><td>{{ $n + 1 }}</td><td>{{ $s->awbs->where('status', 'assigned')->pluck('awb_number')->implode(', ') }}@if($s->is_test) (TEST)@endif</td><td>{{ $s->order->order_number }}</td><td>{{ $to?->name }}</td><td>{{ $to?->postal_code }}</td><td class="r">{{ $s->packages->count() }}</td><td class="r">{{ number_format($s->packages->sum('weight_g') / 1000, 2) }} kg</td><td class="r">{{ $s->cod_amount_minor ? '₹'.number_format($s->cod_amount_minor / 100, 2) : '' }}</td></tr>
@endforeach
</tbody></table>
<table style="margin-top:46px"><tr><td style="border:0">Handed over by<br><br><br>Name and signature</td><td style="border:0">Received by courier<br><br><br>Name, signature, date and time</td></tr></table>
</body></html>
