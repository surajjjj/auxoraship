<?php

namespace App\Modules\Finance;

use App\Models\EInvoice;
use App\Models\IntegrationAccount;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Modules\Connectors\Channels\IndianStates;
use App\Modules\Connectors\Registry;
use App\Support\Audit;
use App\Support\Problem;
use App\Support\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Registers invoices to businesses and exports on the GST invoice portal. The IRN always comes from the portal. */
final class EInvoicing
{
    /** Only business buyers and exports get an IRN. Whether the turnover rule applies is for the company to know. */
    public static function needed(Invoice $i): bool
    {
        return $i->status === 'issued' && in_array($i->type, ['tax_invoice', 'credit_note'], true) && ($i->order?->buyer_gstin || self::export($i));
    }

    private static function export(Invoice $i): bool
    {
        return str_starts_with((string) $i->place_of_supply, '96-');
    }

    public static function register(Invoice $i): EInvoice
    {
        if (! self::needed($i)) {
            throw Problem::conflict('no_irn_needed', 'Only an issued invoice to a buyer with a GSTIN, or an export, gets an IRN. Add the GSTIN to the order first.');
        }
        $a = Registry::active('cleartax') ?? throw Problem::conflict('not_connected', 'Connect an e-invoice account in Settings, under API and connections, first.');
        $body = self::body($i);
        $e = EInvoice::firstOrCreate(['invoice_id' => $i->id], ['integration_account_id' => $a->id]);
        if (in_array($e->status, ['registered', 'cancelled'], true)) {
            return $e;
        }
        // The portal knows each document number once, so asking again after an unclear answer never makes a second IRN.
        $r = Registry::safely($a, fn () => Registry::service($a)->register($body));
        DB::transaction(function () use ($e, $r, $i, $a) {
            if ($r->isOk()) {
                $e->update(['integration_account_id' => $a->id, 'status' => 'registered', 'irn' => $r->data['irn'], 'ack_number' => $r->data['ack_number'], 'ack_at' => $r->data['ack_at'] ? CarbonImmutable::parse($r->data['ack_at'], 'Asia/Kolkata') : null, 'signed_qr' => $r->data['signed_qr'], 'error' => null]);
                $i->update(['document_id' => null]); // The next print carries the IRN and the QR code.
            } else {
                $e->update(['status' => $r->status === 'unknown' ? 'unknown' : 'rejected', 'error' => $r->message]);
            }
            Audit::log('e_invoice.'.$e->status, $e, null, ['number' => $i->number, 'irn' => $e->irn, 'error' => $e->error]);
        });

        return $e;
    }

    public static function cancel(Invoice $i, string $reason, string $text): void
    {
        $e = EInvoice::where('invoice_id', $i->id)->where('status', 'registered')->first() ?? throw Problem::conflict('no_irn', 'This invoice has no active IRN.');
        $a = IntegrationAccount::findOrFail($e->integration_account_id);
        $r = Registry::safely($a, fn () => Registry::service($a)->cancel($e->irn, $reason, $text));
        if (! $r->isOk()) {
            throw Problem::conflict('irn_not_cancelled', $r->message.' After 24 hours the portal takes no cancellation; make a credit note instead.');
        }
        DB::transaction(function () use ($e, $i, $reason, $text) {
            $e->update(['status' => 'cancelled', 'cancelled_at' => now()]);
            $i->update(['status' => 'cancelled', 'document_id' => null]);
            Audit::log('e_invoice.cancelled', $e, null, ['number' => $i->number, 'reason' => $reason, 'text' => $text]);
        });
    }

    private static function rupees(int $minor): float
    {
        return round($minor / 100, 2);
    }

    /** The government format, version 1.1. */
    private static function body(Invoice $i): array
    {
        $o = $i->order()->with('orderAddresses', 'warehouse')->first();
        $t = Tenant::findOrFail(Tenancy::require());
        $w = $o->warehouse ?? throw Problem::conflict('no_warehouse', 'Choose a warehouse for this order first. Its address goes on the e-invoice.');
        $bill = $o->orderAddresses->firstWhere('type', 'billing') ?? $o->orderAddresses->firstWhere('type', 'shipping');
        $ship = $o->orderAddresses->firstWhere('type', 'shipping');
        $gstin = $w->gstin ?? $t->gstin;
        $export = self::export($i);
        if (strlen($i->number) > 16) {
            throw Problem::conflict('number_too_long', 'The portal takes invoice numbers of at most 16 characters. Shorten the prefix under Settings.');
        }
        $line = fn ($a) => array_filter(['Addr1' => mb_substr((string) $a->line1, 0, 100), 'Addr2' => $a->line2 ? mb_substr($a->line2, 0, 100) : null, 'Loc' => mb_substr((string) $a->city, 0, 50), 'Pin' => (int) $a->postal_code]);
        $code = fn ($a) => IndianStates::gstCode($a->state) ?? throw Problem::conflict('state_unknown', "The state \"{$a->state}\" is not known. Correct the address.");
        $abroad = fn ($a) => ['Addr1' => mb_substr((string) $a->line1, 0, 100), 'Loc' => mb_substr((string) $a->city, 0, 50), 'Pin' => 999999, 'Stcd' => '96'];
        $items = [];
        $sum = ['AssVal' => 0, 'CgstVal' => 0, 'SgstVal' => 0, 'IgstVal' => 0];
        foreach ($i->invoiceLines()->orderBy('line_number')->get() as $l) {
            if (! $l->hsn_sac) {
                throw Problem::conflict('hsn_missing', "\"{$l->description}\" has no HSN code. Add it to the product, then make the invoice again.");
            }
            $c = $i->igst_minor ? 0 : intdiv($l->tax_minor, 2);
            $s = $i->igst_minor ? 0 : $l->tax_minor - $c;
            $g = $i->igst_minor ? $l->tax_minor : 0;
            foreach (['AssVal' => $l->taxable_minor, 'CgstVal' => $c, 'SgstVal' => $s, 'IgstVal' => $g] as $k => $v) {
                $sum[$k] += $v;
            }
            $service = str_starts_with($l->hsn_sac, '99');
            $items[] = ['SlNo' => (string) $l->line_number, 'PrdDesc' => mb_substr($l->description, 0, 300), 'IsServc' => $service ? 'Y' : 'N', 'HsnCd' => $l->hsn_sac] + ($service ? [] : ['Qty' => (float) $l->quantity, 'Unit' => 'NOS']) + ['UnitPrice' => round($l->taxable_minor / 100 / max(1, (float) $l->quantity), 3), 'TotAmt' => self::rupees($l->taxable_minor),
                'AssAmt' => self::rupees($l->taxable_minor), 'GstRt' => $l->gst_bp / 100, 'IgstAmt' => self::rupees($g), 'CgstAmt' => self::rupees($c), 'SgstAmt' => self::rupees($s), 'TotItemVal' => self::rupees($l->taxable_minor + $l->tax_minor)];
        }
        $old = $i->type === 'credit_note' ? Invoice::where('order_id', $i->order_id)->where('type', 'tax_invoice')->where('status', 'cancelled')->orderByDesc('created_at')->first() : null;

        return array_filter([
            'Version' => '1.1', 'TranDtls' => ['TaxSch' => 'GST', 'SupTyp' => $export ? ($i->igst_minor ? 'EXPWP' : 'EXPWOP') : 'B2B', 'RegRev' => 'N', 'IgstOnIntra' => 'N'],
            'DocDtls' => ['Typ' => $i->type === 'credit_note' ? 'CRN' : 'INV', 'No' => $i->number, 'Dt' => $i->issued_on->format('d/m/Y')],
            'SellerDtls' => ['Gstin' => $gstin, 'LglNm' => mb_substr($t->legal_name ?: $t->name, 0, 100)] + $line($w) + ['Stcd' => substr($gstin, 0, 2)],
            'BuyerDtls' => ['Gstin' => $export ? 'URP' : $o->buyer_gstin, 'LglNm' => mb_substr($bill->name, 0, 100), 'Pos' => $export ? '96' : (IndianStates::gstCode($ship->state) ?? substr($o->buyer_gstin, 0, 2))] + ($export ? $abroad($bill) : $line($bill) + ['Stcd' => $code($bill)]),
            'ShipDtls' => $export ? null : ['LglNm' => mb_substr($ship->name, 0, 100)] + $line($ship) + ['Stcd' => $code($ship)],
            'ItemList' => $items, 'ValDtls' => array_map(self::rupees(...), $sum) + ['TotInvVal' => self::rupees($i->total_minor)],
            'RefDtls' => $old ? ['PrecDocDtls' => [['InvNo' => $old->number, 'InvDt' => $old->issued_on->format('d/m/Y')]]] : null,
            'ExpDtls' => $export ? ['ForCur' => $o->currency, 'CntCode' => $ship->country] : null,
        ]);
    }
}
