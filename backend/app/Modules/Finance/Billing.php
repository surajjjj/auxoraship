<?php

namespace App\Modules\Finance;

use App\Models\Awb;
use App\Models\BillingDispute;
use App\Models\CodRemittance;
use App\Models\CodRemittanceLine;
use App\Models\CourierInvoice;
use App\Models\CourierInvoiceLine;
use App\Models\Shipment;
use App\Models\ShipmentCharge;
use App\Models\WeightDiscrepancy;
use App\Modules\Events\Outbox;
use App\Support\Audit;
use App\Support\Problem;
use App\Support\Sequence;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

/** Compares what couriers bill and pay with what we expected. */
final class Billing
{
    public static function matchInvoice(CourierInvoice $inv): void
    {
        DB::transaction(function () use ($inv) {
            $lines = CourierInvoiceLine::where('courier_invoice_id', $inv->id)->orderBy('line_number')->get();
            $seen = [];
            foreach ($lines->groupBy('awb_number') as $awb => $group) {
                $a = Awb::where('integration_account_id', $inv->integration_account_id)->where('awb_number', (string) $awb)->first();
                $s = $a?->shipment_id ? Shipment::find($a->shipment_id) : null;
                $expected = $s ? (int) ShipmentCharge::where('shipment_id', $s->id)->where('stage', 'booked')->sum('amount_minor') : null;
                $billed = $group->sum(fn ($l) => $l->amount_minor + $l->tax_minor);
                foreach ($group as $l) {
                    $key = $awb.'|'.$l->charge_type;
                    $dup = isset($seen[$key]) || CourierInvoiceLine::where('awb_number', (string) $awb)->where('charge_type', $l->charge_type)->where('courier_invoice_id', '!=', $inv->id)->whereIn('courier_invoice_id', CourierInvoice::where('integration_account_id', $inv->integration_account_id)->select('id'))->exists();
                    $seen[$key] = true;
                    $close = $expected !== null && abs($billed - $expected) <= max(100, intdiv($expected, 100));
                    $l->update(['shipment_id' => $s?->id, 'expected_minor' => $expected, 'match_status' => $dup ? 'duplicate' : (! $s ? 'unmatched' : ($close ? 'matched' : 'mismatch'))]);
                    if ($s && ! $dup && $l->billed_weight_g) {
                        $declared = $s->chargeable_weight_g ?? (int) $s->packages()->sum('weight_g');
                        if ($l->billed_weight_g > $declared + (int) Settings::get('weight_tolerance_g') && ! WeightDiscrepancy::where('shipment_id', $s->id)->exists()) {
                            $w = WeightDiscrepancy::create(['shipment_id' => $s->id, 'courier_invoice_line_id' => $l->id, 'declared_weight_g' => $declared, 'charged_weight_g' => $l->billed_weight_g, 'difference_minor' => max(0, $billed - (int) $expected), 'dispute_by' => now()->addDays(7)]);
                            Outbox::emit('weight_discrepancy.opened', $w, ['weight_discrepancy_id' => $w->id, 'shipment_id' => $s->id, 'awb' => (string) $awb, 'declared_weight_g' => $declared, 'charged_weight_g' => $l->billed_weight_g, 'difference_minor' => $w->difference_minor]);
                        }
                    }
                }
            }
            $bad = CourierInvoiceLine::where('courier_invoice_id', $inv->id)->where('match_status', '!=', 'matched')->count();
            $inv->update(['status' => $bad ? 'matching' : 'matched']);
        });
    }

    /** The bill replaces the estimates. Both stay visible in the ledger. */
    public static function approve(CourierInvoice $inv): void
    {
        DB::transaction(function () use ($inv) {
            $inv = CourierInvoice::where('id', $inv->id)->lockForUpdate()->first();
            if (! in_array($inv->status, ['matching', 'matched', 'disputed'], true)) {
                throw Problem::conflict('cannot_approve', 'This bill is already approved.');
            }
            if (CourierInvoiceLine::where('courier_invoice_id', $inv->id)->where('match_status', 'duplicate')->exists()) {
                throw Problem::conflict('has_duplicates', 'The courier billed some AWBs twice. Raise a dispute, or accept those lines first.');
            }
            $j = Ledger::post("courier-invoice:{$inv->id}", 'freight_billed', ['5100' => $inv->subtotal_minor, '1400' => $inv->tax_minor, '2100' => -$inv->total_minor], 'courier_invoices', $inv->id, $inv->currency, $inv->invoice_number);
            foreach (CourierInvoiceLine::where('courier_invoice_id', $inv->id)->whereNotNull('shipment_id')->get() as $l) {
                $type = str_contains(strtolower($l->charge_type), 'rto') ? 'rto_freight' : 'freight';
                ShipmentCharge::create(['shipment_id' => $l->shipment_id, 'stage' => 'billed', 'type' => $type, 'amount_minor' => $l->amount_minor, 'currency' => $inv->currency, 'courier_invoice_line_id' => $l->id, 'journal_id' => $j?->id]);
                if ($l->tax_minor) {
                    ShipmentCharge::create(['shipment_id' => $l->shipment_id, 'stage' => 'billed', 'type' => 'tax', 'amount_minor' => $l->tax_minor, 'currency' => $inv->currency, 'courier_invoice_line_id' => $l->id, 'journal_id' => $j?->id]);
                }
                Ledger::reverse(($type === 'rto_freight' ? 'rto' : 'freight')."-estimate:{$l->shipment_id}", 'Billed by the courier');
            }
            $inv->update(['status' => 'approved']);
            Audit::log('courier_invoice.approved', $inv, null, ['total_minor' => $inv->total_minor]);
        });
    }

    public static function paid(CourierInvoice $inv, ?string $reference): void
    {
        DB::transaction(function () use ($inv, $reference) {
            $inv = CourierInvoice::where('id', $inv->id)->lockForUpdate()->first();
            if ($inv->status !== 'approved') {
                throw Problem::conflict('not_approved', 'Approve the bill before you mark it as paid.');
            }
            Ledger::post("courier-invoice-paid:{$inv->id}", 'adjustment', ['2100' => $inv->total_minor, '1200' => -$inv->total_minor], 'courier_invoices', $inv->id, $inv->currency, $reference);
            $inv->update(['status' => 'paid']);
            Audit::log('courier_invoice.paid', $inv, null, ['reference' => $reference]);
        });
    }

    public static function matchCod(CodRemittance $r): void
    {
        foreach (CodRemittanceLine::where('cod_remittance_id', $r->id)->get() as $l) {
            $a = Awb::where('integration_account_id', $r->integration_account_id)->where('awb_number', $l->awb_number)->first();
            $s = $a?->shipment_id ? Shipment::find($a->shipment_id) : null;
            $dup = CodRemittanceLine::where('awb_number', $l->awb_number)->where('id', '!=', $l->id)->whereIn('cod_remittance_id', CodRemittance::where('integration_account_id', $r->integration_account_id)->select('id'))->exists();
            $l->update(['shipment_id' => $s?->id, 'expected_minor' => $s?->cod_amount_minor, 'match_status' => match (true) {
                ! $s => 'unmatched', $dup => 'duplicate', $l->remitted_minor < $s->cod_amount_minor => 'short', $l->remitted_minor > $s->cod_amount_minor => 'excess', default => 'matched'
            }]);
        }
        $bad = CodRemittanceLine::where('cod_remittance_id', $r->id)->where('match_status', '!=', 'matched')->exists();
        $r->update(['status' => $bad ? 'partly_matched' : 'matched']);
    }

    /** The money is in the bank. Only now does the ledger change. */
    public static function codReceived(CodRemittance $r, ?string $utr): void
    {
        DB::transaction(function () use ($r, $utr) {
            $r = CodRemittance::where('id', $r->id)->lockForUpdate()->first();
            if ($r->journal_id) {
                throw Problem::conflict('already_received', 'This payment is already in the ledger.');
            }
            $j = Ledger::post("cod-received:{$r->id}", 'cod_received', ['1200' => $r->net_minor, '5200' => $r->deductions_minor, '1100' => -$r->gross_minor], 'cod_remittances', $r->id, $r->currency, $r->provider_reference);
            $r->update(['journal_id' => $j?->id, 'bank_utr' => $utr ?: $r->bank_utr, 'status' => $r->status === 'matched' ? 'closed' : $r->status]);
            Audit::log('cod_remittance.received', $r, null, ['net_minor' => $r->net_minor, 'utr' => $r->bank_utr]);
            Outbox::emit('cod_remittance.received', $r, ['cod_remittance_id' => $r->id, 'reference' => $r->provider_reference, 'net_minor' => $r->net_minor, 'currency' => $r->currency]);
        });
    }

    /** @param CourierInvoice|WeightDiscrepancy|CodRemittance $about */
    public static function dispute($about, array $d): BillingDispute
    {
        $key = match (true) {
            $about instanceof WeightDiscrepancy => 'weight_discrepancy_id', $about instanceof CodRemittance => 'cod_remittance_id', default => 'courier_invoice_id'
        };
        if (BillingDispute::where($key, $about->id)->whereNotIn('status', ['closed', 'rejected'])->exists()) {
            throw Problem::conflict('already_disputed', 'There is already an open dispute for this.');
        }

        return DB::transaction(function () use ($about, $d, $key) {
            $x = BillingDispute::create([$key => $about->id, 'number' => Sequence::number('DSP'), 'claimed_minor' => $d['claimed_minor'], 'provider_ticket' => $d['provider_ticket'] ?? null]);
            $about->update(['status' => 'disputed'] + ($about instanceof WeightDiscrepancy ? ['evidence_keys' => $d['evidence_keys'] ?? []] : []));
            Audit::log('dispute.opened', $x, null, ['claimed_minor' => $d['claimed_minor'], 'note' => $d['note'] ?? null]);

            return $x;
        });
    }

    /** Couriers do not document a dispute API, so a person sends it and records the answer here. */
    public static function settle(BillingDispute $x, string $status, ?int $settled, ?string $ticket): BillingDispute
    {
        return DB::transaction(function () use ($x, $status, $settled, $ticket) {
            $x = BillingDispute::where('id', $x->id)->lockForUpdate()->first();
            if (in_array($x->status, ['accepted', 'partly_accepted', 'rejected', 'closed'], true)) {
                throw Problem::conflict('dispute_closed', 'This dispute already has an answer.');
            }
            $won = in_array($status, ['accepted', 'partly_accepted'], true);
            if ($won && (! $settled || $settled > $x->claimed_minor)) {
                throw Problem::invalid('settled_minor', 'Give the amount the courier agreed to, not more than the claim.');
            }
            $x->update(['status' => $status, 'settled_minor' => $won ? $settled : ($status === 'rejected' ? 0 : null), 'provider_ticket' => $ticket ?? $x->provider_ticket]);
            if ($won) {
                $credit = $x->cod_remittance_id ? '1100' : '5100';
                Ledger::post("dispute:{$x->id}", 'adjustment', [$x->cod_remittance_id ? '1200' : '2100' => $settled, $credit => -$settled], 'billing_disputes', $x->id, 'INR', $x->number);
            }
            if ($x->weight_discrepancy_id && $status !== 'submitted') {
                WeightDiscrepancy::where('id', $x->weight_discrepancy_id)->update(['status' => $won ? 'won' : 'lost']);
            }
            Audit::log('dispute.'.$status, $x, null, ['settled_minor' => $settled]);

            return $x;
        });
    }
}
