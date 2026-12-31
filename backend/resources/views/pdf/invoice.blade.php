@php($r = fn ($v) => number_format($v / 100, 2))
<!doctype html><html><head><meta charset="utf-8"><style>
@page{margin:30px 34px}body{font-family:DejaVu Sans,sans-serif;font-size:9px;color:#111;line-height:1.45}table{width:100%;border-collapse:collapse}.l th{text-align:left;border-bottom:1.5px solid #111;padding:5px}.l td{border-bottom:.5px solid #bbb;padding:5px;vertical-align:top}h1{font-size:17px;margin:0}.r,.l th.r{text-align:right}.n td{border:0;padding:0 0 12px;vertical-align:top}
</style></head><body>
<table class="n"><tr><td><h1>{{ $i->type === 'credit_note' ? 'Credit note' : 'Tax invoice' }}</h1><b>{{ $t->legal_name ?: $t->name }}</b><br>@if($w){{ $w->line1 }}@if($w->line2), {{ $w->line2 }}@endif<br>{{ $w->city }}, {{ $w->state }} {{ $w->postal_code }}<br>@endif GSTIN {{ $t->gstin }}</td>
<td class="r">Number <b>{{ $i->number }}</b><br>Date {{ $i->issued_on->format('j M Y') }}<br>Order {{ $o->order_number }}<br>Order date {{ $o->placed_at->setTimezone('Asia/Kolkata')->format('j M Y') }}<br>Place of supply {{ $i->place_of_supply }}<br>Reverse charge: No</td></tr>
<tr>@foreach(['Bill to' => $bill ?? $ship, 'Ship to' => $ship] as $title => $a)<td>@if($a)<b>{{ $title }}</b><br>{{ $a->name }}<br>{{ $a->line1 }}@if($a->line2), {{ $a->line2 }}@endif<br>{{ $a->city }}, {{ $a->state }} {{ $a->postal_code }}@endif</td>@endforeach</tr></table>
<table class="l"><thead><tr><th>#</th><th>Item</th><th>HSN/SAC</th><th class="r">Qty</th><th class="r">Taxable ₹</th><th class="r">GST</th><th class="r">Tax ₹</th><th class="r">Total ₹</th></tr></thead><tbody>
@foreach($lines as $x)<tr><td>{{ $x->line_number }}</td><td>{{ $x->description }}</td><td>{{ $x->hsn_sac }}</td><td class="r">{{ (float) $x->quantity }}</td><td class="r">{{ $r($x->taxable_minor) }}</td><td class="r">{{ $x->gst_bp / 100 }}%</td><td class="r">{{ $r($x->tax_minor) }}</td><td class="r">{{ $r($x->taxable_minor + $x->tax_minor) }}</td></tr>@endforeach
</tbody></table>
<table style="margin-top:10px;width:46%;margin-left:54%">
@foreach(array_filter(['Taxable value' => $i->taxable_minor, 'CGST' => $i->cgst_minor, 'SGST' => $i->sgst_minor, 'IGST' => $i->igst_minor]) as $k => $v)<tr><td>{{ $k }}</td><td class="r">₹{{ $r($v) }}</td></tr>@endforeach
<tr><td style="border-top:1.5px solid #111;padding-top:4px"><b>Total</b></td><td class="r" style="border-top:1.5px solid #111;padding-top:4px"><b>₹{{ $r($i->total_minor) }}</b></td></tr></table>
<p style="margin-top:30px">This is a computer-made document and needs no signature.</p>
</body></html>
