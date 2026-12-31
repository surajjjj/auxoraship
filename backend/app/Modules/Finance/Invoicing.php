<?php

namespace App\Modules\Finance;

use App\Models\Document;
use App\Models\EInvoice;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Order;
use App\Models\Tenant;
use App\Modules\Connectors\Channels\IndianStates;
use App\Modules\Shipments\Documents;
use App\Support\Audit;
use App\Support\Problem;
use App\Support\Sequence;
use App\Support\Settings;
use App\Support\Tenancy;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** GST invoices with prices that include tax. The numbers run on without gaps inside a financial year. */
final class Invoicing
{
    private const RATES = [0, 25, 300, 500, 1200, 1800, 2800, 4000];

    public static function year(?\DateTimeInterface $d = null): string
    {
        $d = CarbonImmutable::instance($d ?? now())->setTimezone('Asia/Kolkata');
        $y = $d->month >= 4 ? $d->year : $d->year - 1;

        return $y.'-'.substr((string) ($y + 1), 2);
    }

    public static function forOrder(Order $o): Invoice
    {
        if ($old = Invoice::where('order_id', $o->id)->where('type', 'tax_invoice')->where('status', 'issued')->first()) {
            return $old;
        }
        $t = Tenant::findOrFail(Tenancy::require());
        if (! $t->gstin) {
            throw Problem::conflict('gstin_missing', 'Add your GSTIN under Settings before you make a GST invoice.');
        }
        if ($o->total_minor <= 0) {
            throw Problem::conflict('nothing_to_invoice', 'This order has no amount to invoice.');
        }

        return DB::transaction(function () use ($o, $t) {
            $items = $o->orderItems()->with('sku.product')->get()->filter(fn ($i) => $i->quantity > $i->cancelled_quantity);
            $abroad = $o->orderAddresses()->where('type', 'shipping')->value('country') !== 'IN';
            // With a letter of undertaking (LUT) an export carries no tax. Without it IGST is paid and claimed back.
            $free = $abroad && Settings::get('export.lut');
            $rows = $items->map(fn ($i) => ['text' => $i->name, 'hsn' => $i->hsn_code ?? $i->sku?->product?->hsn_code, 'qty' => $i->quantity - $i->cancelled_quantity, 'gross' => intdiv($i->total_minor * ($i->quantity - $i->cancelled_quantity), $i->quantity), 'bp' => $i->sku?->product?->tax_rate_bp ?? self::rate($i->tax_minor, $i->total_minor)])->values()->all();
            $top = max([0, ...array_column($rows, 'bp')]);
            if ($o->shipping_minor > 0) {
                $rows[] = ['text' => 'Shipping', 'hsn' => '996812', 'qty' => 1, 'gross' => $o->shipping_minor, 'bp' => $top];
            }
            if ($free) {
                $rows = array_map(fn ($x) => ['bp' => 0] + $x, $rows);
            }
            // An order-level discount is spread over the lines, so the invoice always equals what the buyer pays.
            $sum = max(1, array_sum(array_column($rows, 'gross')));
            $left = $o->total_minor;
            $n = count($rows);
            foreach ($rows as $k => &$row) {
                $row['gross'] = $k === $n - 1 ? $left : intdiv($row['gross'] * $o->total_minor, $sum);
                $left -= $row['gross'];
                $row['taxable'] = (int) round($row['gross'] * 10000 / (10000 + $row['bp']));
                $row['tax'] = $row['gross'] - $row['taxable'];
            }
            unset($row);
            $state = $o->orderAddresses()->where('type', 'shipping')->value('state');
            $pos = $abroad ? '96' : IndianStates::gstCode($state);
            $state = $abroad ? 'Other countries' : $state;
            $same = $pos === null || $pos === substr($t->gstin, 0, 2);
            $tax = array_sum(array_column($rows, 'tax'));
            $year = self::year();
            $inv = Invoice::create(['number' => Sequence::number(Settings::get('invoice_prefix').'-'.str_replace('-', '', $year), 5), 'financial_year' => $year, 'type' => 'tax_invoice', 'order_id' => $o->id, 'issued_on' => now('Asia/Kolkata')->toDateString(), 'place_of_supply' => $pos ? "$pos-$state" : $state, 'currency' => $o->currency,
                'taxable_minor' => $o->total_minor - $tax, 'cgst_minor' => $same ? intdiv($tax, 2) : 0, 'sgst_minor' => $same ? $tax - intdiv($tax, 2) : 0, 'igst_minor' => $same ? 0 : $tax, 'total_minor' => $o->total_minor, 'status' => 'issued']);
            foreach ($rows as $k => $r) {
                InvoiceLine::create(['invoice_id' => $inv->id, 'line_number' => $k + 1, 'description' => mb_substr($r['text'], 0, 300), 'hsn_sac' => $r['hsn'], 'quantity' => $r['qty'], 'taxable_minor' => $r['taxable'], 'gst_bp' => $r['bp'], 'tax_minor' => $r['tax']]);
            }
            Audit::log('invoice.issued', $inv, null, ['number' => $inv->number, 'total_minor' => $inv->total_minor]);

            return $inv;
        });
    }

    /** The nearest legal GST rate for the tax the store reported. */
    private static function rate(int $tax, int $gross): int
    {
        if ($tax <= 0 || $gross <= $tax) {
            return 0;
        }
        $bp = $tax * 10000 / ($gross - $tax);
        $r = self::RATES;
        usort($r, fn ($a, $b) => abs($a - $bp) <=> abs($b - $bp));

        return $r[0];
    }

    public static function document(Invoice $i): Document
    {
        if ($i->document_id) {
            return Document::findOrFail($i->document_id);
        }
        $o = $i->order()->with('orderAddresses')->first();
        $pdf = Pdf::loadView('pdf.invoice', ['i' => $i, 'lines' => $i->invoiceLines()->orderBy('line_number')->get(), 'o' => $o, 't' => Tenant::find(Tenancy::require()), 'w' => $o->warehouse, 'bill' => $o->orderAddresses->firstWhere('type', 'billing'), 'ship' => $o->orderAddresses->firstWhere('type', 'shipping'), 'e' => $e = EInvoice::where('invoice_id', $i->id)->whereNotNull('irn')->first(), 'qr' => $e?->signed_qr ? self::qr($e->signed_qr) : null])->setPaper('a4')->output();
        $d = Documents::store('invoice', $pdf, 'application/pdf', null, 'auxoraship', 'A4');
        $i->update(['document_id' => $d->id]);

        return $d;
    }

    private static function qr(string $text): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(300, 0), new SvgImageBackEnd)))->writeString($text);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /** An issued invoice is never edited. It is cancelled by a credit note for the full amount. */
    public static function creditNote(Invoice $i): Invoice
    {
        return DB::transaction(function () use ($i) {
            $i = Invoice::where('id', $i->id)->lockForUpdate()->first();
            if ($i->status !== 'issued' || $i->type !== 'tax_invoice') {
                throw Problem::conflict('cannot_credit', 'Only an issued invoice can get a credit note.');
            }
            $year = self::year();
            $c = Invoice::create($i->only('order_id', 'place_of_supply', 'currency', 'taxable_minor', 'cgst_minor', 'sgst_minor', 'igst_minor', 'total_minor') + ['number' => Sequence::number('CN-'.str_replace('-', '', $year), 5), 'financial_year' => $year, 'type' => 'credit_note', 'issued_on' => now('Asia/Kolkata')->toDateString(), 'status' => 'issued']);
            foreach ($i->invoiceLines as $l) {
                InvoiceLine::create(['invoice_id' => $c->id] + $l->only('line_number', 'description', 'hsn_sac', 'quantity', 'taxable_minor', 'gst_bp', 'tax_minor'));
            }
            $i->update(['status' => 'cancelled']);
            Audit::log('invoice.credited', $i, null, ['credit_note' => $c->number]);

            return $c;
        });
    }
}
