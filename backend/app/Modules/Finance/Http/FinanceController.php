<?php

namespace App\Modules\Finance\Http;

use App\Models\BillingDispute;
use App\Models\CodRemittance;
use App\Models\CodRemittanceLine;
use App\Models\CourierInvoice;
use App\Models\CourierInvoiceLine;
use App\Models\Document;
use App\Models\EInvoice;
use App\Models\IntegrationAccount;
use App\Models\Invoice;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerJournal;
use App\Models\Order;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationRun;
use App\Models\Refund;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\WeightDiscrepancy;
use App\Modules\Connectors\Registry;
use App\Modules\Files\Http\FileController;
use App\Modules\Finance\Billing;
use App\Modules\Finance\EInvoicing;
use App\Modules\Finance\Invoicing;
use App\Modules\Finance\Ledger;
use App\Modules\Finance\RunReconciliation;
use App\Modules\Returns\ReturnService;
use App\Modules\Shipments\Documents;
use App\Support\Audit;
use App\Support\Listing;
use App\Support\Problem;
use App\Support\Settings;
use App\Support\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class FinanceController
{
    // ---- Ledger and wallets

    public function accounts()
    {
        return response()->json(['data' => LedgerAccount::orderBy('code')->get()->map(fn ($a) => $a->only('id', 'code', 'name', 'type', 'currency') + ['balance_minor' => Ledger::balance($a->id)])]);
    }

    public function entries(Request $r)
    {
        $q = LedgerEntry::with('journal', 'account');
        if ($c = $r->query('account_code')) {
            $q->whereIn('account_id', LedgerAccount::whereIn('code', explode(',', $c))->select('id'));
        }
        if ($r->query('from') || $r->query('to')) {
            $q->whereIn('journal_id', LedgerJournal::query()->when($r->query('from'), fn ($x, $v) => $x->where('occurred_at', '>=', CarbonImmutable::parse($v, 'Asia/Kolkata')->utc()))
                ->when($r->query('to'), fn ($x, $v) => $x->where('occurred_at', '<=', CarbonImmutable::parse($v, 'Asia/Kolkata')->endOfDay()->utc()))->select('id'));
        }

        return Listing::page($r, $q, fn ($e) => ['id' => $e->id, 'journal_id' => $e->journal_id, 'type' => $e->journal->type, 'account_code' => $e->account->code, 'account_name' => $e->account->name, 'amount_minor' => $e->amount_minor, 'currency' => $e->currency, 'occurred_at' => $e->journal->occurred_at, 'source_type' => $e->journal->source_type, 'source_id' => $e->journal->source_id, 'memo' => $e->journal->memo]);
    }

    private static function wallet(Wallet $w): array
    {
        $a = $w->integrationAccount;

        return $w->only('id', 'integration_account_id', 'provider_balance_minor', 'provider_balance_at', 'low_balance_minor') + ['provider_name' => $a->label, 'environment' => $a->environment, 'ledger_balance_minor' => Ledger::balance($w->ledger_account_id), 'currency' => 'INR'];
    }

    public function wallets(Request $r)
    {
        return Listing::page($r, Wallet::with('integrationAccount')->whereIn('integration_account_id', IntegrationAccount::where('status', '!=', 'revoked')->select('id')), self::wallet(...));
    }

    public function updateWallet(Request $r, string $id)
    {
        $w = Wallet::findOrFail($id);
        $w->fill($r->validate(['low_balance_minor' => 'nullable|integer|min:0', 'provider_balance_minor' => 'sometimes|nullable|integer']));
        if ($w->isDirty('provider_balance_minor')) {
            $w->provider_balance_at = now();
        }
        Audit::save('wallet.updated', $w);

        return response()->json(self::wallet($w));
    }

    public function walletTransactions(Request $r, string $id)
    {
        return Listing::page($r, WalletTransaction::where('wallet_id', Wallet::findOrFail($id)->id), null, ['created_at' => 'created_at', 'occurred_at' => 'occurred_at'], '-occurred_at');
    }

    /** No connected courier documents a wallet API, so a person records what the courier panel shows. */
    public function addWalletTransaction(Request $r, string $id)
    {
        $d = $r->validate(['type' => 'required|in:recharge,debit', 'amount_minor' => 'required|integer|min:1', 'reference' => 'required|string|max:120', 'occurred_at' => 'nullable|date', 'awb_number' => 'nullable|string|max:60']);
        $w = Wallet::findOrFail($id);
        $t = DB::transaction(function () use ($w, $d) {
            if (WalletTransaction::where('wallet_id', $w->id)->where('provider_transaction_id', $d['reference'])->exists()) {
                throw Problem::invalid('reference', 'This reference is already recorded.', 'duplicate');
            }
            $code = LedgerAccount::findOrFail($w->ledger_account_id)->code;
            $up = $d['type'] === 'recharge';
            $j = Ledger::post("wallet:{$w->id}:{$d['reference']}", $up ? 'wallet_topup' : 'wallet_debit', $up ? [$code => $d['amount_minor'], '1200' => -$d['amount_minor']] : ['2100' => $d['amount_minor'], $code => -$d['amount_minor']], 'wallets', $w->id, 'INR', $d['reference']);
            $t = WalletTransaction::create(['wallet_id' => $w->id, 'provider_transaction_id' => $d['reference'], 'type' => $d['type'], 'amount_minor' => $d['amount_minor'], 'awb_number' => $d['awb_number'] ?? null, 'occurred_at' => $d['occurred_at'] ?? now(), 'journal_id' => $j?->id]);
            Audit::log('wallet.transaction', $w, null, $d);

            return $t;
        });

        return response()->json($t, 201);
    }

    // ---- Courier bills

    private static function bill(CourierInvoice $i): array
    {
        return $i->only('id', 'invoice_number', 'integration_account_id', 'period_start', 'period_end', 'subtotal_minor', 'tax_minor', 'total_minor', 'currency', 'due_on', 'status', 'created_at') + ['account' => $i->integrationAccount->label,
            'matched_lines' => $i->courierInvoiceLines()->whereIn('match_status', ['matched', 'accepted'])->count(), 'mismatched_lines' => $i->courierInvoiceLines()->whereNotIn('match_status', ['matched', 'accepted'])->count()];
    }

    public function bills(Request $r)
    {
        return Listing::page($r, Listing::filter($r, CourierInvoice::with('integrationAccount'), ['status', 'integration_account_id']), self::bill(...));
    }

    public function billLines(Request $r, string $id)
    {
        $q = Listing::filter($r, CourierInvoiceLine::where('courier_invoice_id', CourierInvoice::findOrFail($id)->id), ['match_status']);

        return Listing::page($r, $q, fn ($l) => $l->only('id', 'line_number', 'awb_number', 'shipment_id', 'charge_type', 'billed_weight_g', 'zone', 'amount_minor', 'tax_minor', 'expected_minor', 'match_status'), ['line_number' => 'line_number', 'created_at' => 'created_at'], 'line_number');
    }

    public function acceptLine(string $id)
    {
        $l = CourierInvoiceLine::findOrFail($id);
        if (! in_array($l->match_status, ['mismatch', 'unmatched'], true)) {
            throw Problem::conflict('cannot_accept', $l->match_status === 'duplicate' ? 'This AWB is billed twice. Raise a dispute.' : 'This line needs no decision.');
        }
        $l->match_status = 'accepted';
        Audit::save('courier_invoice.line_accepted', $l);
        WeightDiscrepancy::where('courier_invoice_line_id', $l->id)->where('status', 'open')->update(['status' => 'accepted']);

        return response()->json($l);
    }

    public function approveBill(string $id)
    {
        Billing::approve(CourierInvoice::findOrFail($id));

        return response()->json(self::bill(CourierInvoice::findOrFail($id)));
    }

    public function payBill(Request $r, string $id)
    {
        Billing::paid(CourierInvoice::findOrFail($id), $r->validate(['reference' => 'required|string|max:120'])['reference']);

        return response()->json(self::bill(CourierInvoice::findOrFail($id)));
    }

    private const DISPUTE = ['claimed_minor' => 'required|integer|min:1', 'note' => 'required|string|max:1000', 'evidence_keys' => 'nullable|array|max:10', 'evidence_keys.*' => 'string|max:300', 'provider_ticket' => 'nullable|string|max:120'];

    private function openDispute(Request $r, $about)
    {
        $d = $r->validate(self::DISPUTE);
        FileController::own($d['evidence_keys'] ?? []);

        return response()->json(Billing::dispute($about, $d)->refresh()->only('id', 'number', 'claimed_minor', 'settled_minor', 'status', 'provider_ticket'), 201);
    }

    public function disputeBill(Request $r, string $id)
    {
        return $this->openDispute($r, CourierInvoice::findOrFail($id));
    }

    public function disputeWeight(Request $r, string $id)
    {
        return $this->openDispute($r, WeightDiscrepancy::findOrFail($id));
    }

    public function disputeCod(Request $r, string $id)
    {
        return $this->openDispute($r, CodRemittance::findOrFail($id));
    }

    public function disputes(Request $r)
    {
        return Listing::page($r, Listing::filter($r, BillingDispute::query(), ['status']), fn ($d) => $d->only('id', 'number', 'claimed_minor', 'settled_minor', 'status', 'provider_ticket', 'courier_invoice_id', 'weight_discrepancy_id', 'cod_remittance_id', 'created_at') + ['about' => $d->weight_discrepancy_id ? 'Weight' : ($d->cod_remittance_id ? 'COD' : 'Courier bill')]);
    }

    public function settleDispute(Request $r, string $id)
    {
        $d = $r->validate(['status' => 'required|in:submitted,accepted,partly_accepted,rejected,closed', 'settled_minor' => 'nullable|integer|min:0', 'provider_ticket' => 'nullable|string|max:120']);

        return response()->json(Billing::settle(BillingDispute::findOrFail($id), $d['status'], $d['settled_minor'] ?? null, $d['provider_ticket'] ?? null));
    }

    public function weights(Request $r)
    {
        return Listing::page($r, Listing::filter($r, WeightDiscrepancy::with('shipment.awbs', 'shipment.packages'), ['status']), fn ($w) => $w->only('id', 'shipment_id', 'declared_weight_g', 'charged_weight_g', 'difference_minor', 'status', 'dispute_by', 'evidence_keys', 'created_at')
            + ['awb_number' => $w->shipment->awbs->firstWhere('is_primary', true)?->awb_number, 'shipment_number' => $w->shipment->number, 'packages' => $w->shipment->packages->map(fn ($p) => $p->only('weight_g', 'length_mm', 'width_mm', 'height_mm'))]);
    }

    public function acceptWeight(string $id)
    {
        $w = WeightDiscrepancy::where('status', 'open')->findOrFail($id);
        $w->status = 'accepted';
        Audit::save('weight.accepted', $w);
        if ($w->courier_invoice_line_id) {
            CourierInvoiceLine::where('id', $w->courier_invoice_line_id)->where('match_status', 'mismatch')->update(['match_status' => 'accepted']);
        }

        return response()->json($w);
    }

    // ---- COD

    private static function cod(CodRemittance $c): array
    {
        return $c->only('id', 'integration_account_id', 'provider_reference', 'bank_utr', 'remitted_on', 'gross_minor', 'deductions_minor', 'net_minor', 'currency', 'status', 'created_at') + ['account' => $c->integrationAccount->label, 'lines' => $c->codRemittanceLines()->count(), 'bad_lines' => $c->codRemittanceLines()->where('match_status', '!=', 'matched')->count(), 'received' => $c->journal_id !== null];
    }

    public function remittances(Request $r)
    {
        return Listing::page($r, Listing::filter($r, CodRemittance::with('integrationAccount'), ['status', 'integration_account_id']), self::cod(...));
    }

    public function remittanceLines(Request $r, string $id)
    {
        return Listing::page($r, Listing::filter($r, CodRemittanceLine::where('cod_remittance_id', CodRemittance::findOrFail($id)->id), ['match_status']), fn ($l) => $l->only('id', 'awb_number', 'shipment_id', 'expected_minor', 'remitted_minor', 'match_status'));
    }

    public function codReceived(Request $r, string $id)
    {
        Billing::codReceived(CodRemittance::findOrFail($id), $r->validate(['bank_utr' => 'nullable|string|max:60'])['bank_utr'] ?? null);

        return response()->json(self::cod(CodRemittance::findOrFail($id)));
    }

    /** Delivered COD parcels that no remittance covers yet, by courier and age. */
    public function codDue()
    {
        return response()->json(['data' => DB::select("select a.id as integration_account_id, a.label as account, count(*) as parcels, sum(s.cod_amount_minor)::bigint as due_minor, min(s.delivered_at) as oldest,
            coalesce(sum(s.cod_amount_minor) filter (where s.delivered_at < now() - make_interval(days => ?)),0)::bigint as late_minor
            from shipments s join courier_services cs on cs.id=s.courier_service_id join integration_accounts a on a.id=cs.integration_account_id
            where s.tenant_id=? and not s.is_test and s.status='delivered' and s.cod_amount_minor>0 and not exists (select 1 from cod_remittance_lines l where l.shipment_id=s.id) group by 1,2 order by 4 desc", [(int) Settings::get('cod_remit_days'), Tenancy::require()])]);
    }

    // ---- Tax invoices

    private static function invoice(Invoice $i): array
    {
        return $i->only('id', 'number', 'financial_year', 'type', 'order_id', 'issued_on', 'place_of_supply', 'currency', 'taxable_minor', 'cgst_minor', 'sgst_minor', 'igst_minor', 'total_minor', 'status', 'created_at') + ['order_number' => $i->order?->order_number, 'e_invoice' => ($e = EInvoice::where('invoice_id', $i->id)->first()) ? $e->only('status', 'irn', 'ack_number', 'ack_at', 'error', 'cancelled_at') : null, 'e_invoice_needed' => ! $e && EInvoicing::needed($i), 'document' => $i->document_id ? Documents::present(Document::findOrFail($i->document_id)) : null];
    }

    public function invoices(Request $r)
    {
        return Listing::page($r, Listing::filter($r, Invoice::with('order')->where('type', '!=', 'platform_invoice'), ['type', 'order_id', 'financial_year']), self::invoice(...));
    }

    public function makeInvoice(string $id)
    {
        $i = Invoicing::forOrder(Order::findOrFail($id));
        if (EInvoicing::needed($i) && Registry::active('cleartax')) {
            EInvoicing::register($i);
        }
        Invoicing::document($i);

        return response()->json(self::invoice($i->refresh()), 201);
    }

    public function registerInvoice(string $id)
    {
        $i = Invoice::findOrFail($id);
        EInvoicing::register($i);
        Invoicing::document($i->refresh());

        return response()->json(self::invoice($i->refresh()));
    }

    public function cancelRegistration(Request $r, string $id)
    {
        $d = $r->validate(['reason' => 'required|in:1,2,3,4', 'text' => 'required|string|max:100']);
        $i = Invoice::findOrFail($id);
        EInvoicing::cancel($i, $d['reason'], $d['text']);

        return response()->json(self::invoice($i->refresh()));
    }

    public function creditNote(string $id)
    {
        $i = Invoicing::creditNote(Invoice::findOrFail($id));
        Invoicing::document($i);

        return response()->json(self::invoice($i->refresh()), 201);
    }

    // ---- Refunds

    public function refunds(Request $r)
    {
        return Listing::page($r, Listing::filter($r, Refund::with('order'), ['status', 'order_id']), fn ($x) => $x->only('id', 'order_id', 'return_id', 'amount_minor', 'currency', 'method', 'status', 'external_reference', 'created_at') + ['order_number' => $x->order->order_number]);
    }

    public function storeRefund(Request $r)
    {
        $d = $r->validate(['order_id' => 'required|uuid', 'return_id' => 'nullable|uuid', 'amount_minor' => 'required|integer|min:1', 'currency' => 'required|string|size:3', 'method' => 'required|string|max:40']);
        $o = Order::findOrFail($d['order_id']);
        if ($d['currency'] !== $o->currency) {
            throw Problem::invalid('currency', "The order is in {$o->currency}.");
        }
        if (! empty($d['return_id']) && ! $o->returns()->whereKey($d['return_id'])->exists()) {
            throw Problem::invalid('return_id', 'This return belongs to another order.');
        }

        return response()->json(ReturnService::refund($o, $d)->refresh(), 201);
    }

    public function closeRefund(Request $r, string $id)
    {
        $d = $r->validate(['paid' => 'required|boolean', 'reference' => 'required_if:paid,true|nullable|string|max:120']);

        return response()->json(ReturnService::refundPaid(Refund::findOrFail($id), $d['paid'], $d['reference'] ?? null));
    }

    // ---- Reconciliation

    public function reconcile(Request $r)
    {
        $d = $r->validate(['type' => 'required|in:cod,freight,wallet,orders,tracking', 'integration_account_id' => 'nullable|uuid', 'period_start' => 'required|date', 'period_end' => 'required|date|after_or_equal:period_start']);
        if (! empty($d['integration_account_id'])) {
            IntegrationAccount::findOrFail($d['integration_account_id']);
        }
        $x = ReconciliationRun::create($d + ['status' => 'running']);
        RunReconciliation::dispatch($x->id);

        return response()->json($x->refresh(), 202);
    }

    public function reconciliations(Request $r)
    {
        return Listing::page($r, Listing::filter($r, ReconciliationRun::query(), ['type', 'status']));
    }

    public function reconciliation(string $id)
    {
        $x = ReconciliationRun::findOrFail($id);

        return response()->json($x->toArray() + ['items' => ReconciliationItem::where('reconciliation_run_id', $x->id)->orderBy('created_at')->limit(500)->get()]);
    }

    public function explainItem(Request $r, string $id)
    {
        $d = $r->validate(['status' => 'required|in:open,explained,disputed', 'note' => 'required|string|max:500']);
        $i = ReconciliationItem::findOrFail($id);
        $i->fill($d);
        Audit::save('reconciliation.item_'.$d['status'], $i);

        return response()->json($i);
    }
}
