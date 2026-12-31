<?php

namespace App\Modules\Finance;

use App\Models\CodRemittanceLine;
use App\Models\CourierInvoice;
use App\Models\CourierInvoiceLine;
use App\Models\CourierService;
use App\Models\IntegrationAccount;
use App\Models\ReconciliationItem;
use App\Models\ReconciliationRun;
use App\Models\Shipment;
use App\Models\Wallet;
use App\Modules\Events\Outbox;
use App\Modules\Orders\ChannelSync;
use App\Modules\Tracking\Tracker;
use App\Support\Settings;
use Carbon\CarbonImmutable;

final class Reconciler
{
    public static function run(ReconciliationRun $run): void
    {
        $from = CarbonImmutable::parse($run->period_start->toDateString(), 'Asia/Kolkata')->utc();
        $to = CarbonImmutable::parse($run->period_end->toDateString(), 'Asia/Kolkata')->endOfDay()->utc();
        $ok = 0;
        $items = [];
        $mine = fn ($q) => $q->where('is_test', false)->when($run->integration_account_id, fn ($x) => $x->whereIn('courier_service_id', CourierService::where('integration_account_id', $run->integration_account_id)->select('id')));
        try {
            switch ($run->type) {
                case 'cod':
                    $late = now()->subDays((int) Settings::get('cod_remit_days'));
                    foreach ($mine(Shipment::where('status', 'delivered')->where('cod_amount_minor', '>', 0)->whereBetween('delivered_at', [$from, $to]))->lazyById(500) as $s) {
                        $got = (int) CodRemittanceLine::where('shipment_id', $s->id)->where('match_status', '!=', 'duplicate')->sum('remitted_minor');
                        if ($got === $s->cod_amount_minor) {
                            $ok++;
                        } elseif ($got > 0 || $s->delivered_at->lt($late)) {
                            $items[] = ['shipments', $s->id, $s->cod_amount_minor, $got, $got ? 'The courier paid a different amount.' : 'Not paid by the courier yet.'];
                        }
                    }
                    break;
                case 'freight':
                    $bills = CourierInvoice::whereBetween('period_end', [$run->period_start, $run->period_end])->when($run->integration_account_id, fn ($q) => $q->where('integration_account_id', $run->integration_account_id))->select('id');
                    foreach (CourierInvoiceLine::whereIn('courier_invoice_id', $bills)->get()->groupBy('awb_number') as $awb => $g) {
                        $bad = $g->first(fn ($l) => $l->match_status !== 'matched' && $l->match_status !== 'accepted');
                        if (! $bad) {
                            $ok++;

                            continue;
                        }
                        $items[] = ['courier_invoice_lines', $bad->id, (int) $bad->expected_minor, $g->sum(fn ($l) => $l->amount_minor + $l->tax_minor), "AWB $awb: ".['unmatched' => 'not in our shipments', 'duplicate' => 'billed twice', 'mismatch' => 'different from the quoted price', 'disputed' => 'in dispute'][$bad->match_status]];
                    }
                    break;
                case 'wallet':
                    foreach (Wallet::whereNotNull('provider_balance_minor')->when($run->integration_account_id, fn ($q) => $q->where('integration_account_id', $run->integration_account_id))->get() as $w) {
                        $ours = Ledger::balance($w->ledger_account_id);
                        $ours === $w->provider_balance_minor ? $ok++ : $items[] = ['wallets', $w->id, $ours, $w->provider_balance_minor, 'The wallet balance is different from the ledger.'];
                    }
                    break;
                case 'orders':
                    foreach (IntegrationAccount::where('kind', 'channel')->where('status', 'active')->when($run->integration_account_id, fn ($q) => $q->where('id', $run->integration_account_id))->get() as $a) {
                        $r = ChannelSync::pull($a, 'reconcile', $from->toIso8601ZuluString());
                        $ok += $r->read_count - $r->changed_count - $r->error_count;
                        if ($r->changed_count) {
                            $items[] = ['sync_runs', $r->id, null, null, "{$a->label}: {$r->changed_count} orders were missing or old. They are corrected now."];
                        }
                        if ($r->status === 'failed' || $r->error_count) {
                            $items[] = ['sync_runs', $r->id, null, null, "{$a->label}: ".($r->error ?? 'the store could not be read.')];
                        }
                    }
                    break;
                case 'tracking':
                    foreach ($mine(Shipment::whereIn('status', Tracker::MOVING)->whereBetween('created_at', [$from, $to]))->lazyById(500) as $s) {
                        $last = $s->trackingEvents()->max('occurred_at');
                        $last && CarbonImmutable::parse($last)->gt(now()->subDays(3)) || $s->created_at->gt(now()->subDays(2)) ? $ok++ : $items[] = ['shipments', $s->id, null, null, "{$s->number}: no new scan for three days."];
                    }
                    break;
            }
            foreach ($items as [$type, $id, $expected, $actual, $note]) {
                ReconciliationItem::create(['reconciliation_run_id' => $run->id, 'subject_type' => $type, 'subject_id' => $id, 'expected_minor' => $expected, 'actual_minor' => $actual, 'note' => $note]);
            }
            $run->update(['status' => 'completed', 'matched_count' => $ok, 'mismatch_count' => count($items), 'difference_minor' => array_sum(array_map(fn ($i) => (int) $i[3] - (int) $i[2], $items))]);
            if ($items) {
                Outbox::emit('reconciliation.mismatch_found', $run, ['reconciliation_id' => $run->id, 'type' => $run->type, 'count' => count($items), 'difference_minor' => $run->difference_minor]);
            }
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed']);
            throw $e;
        }
    }
}
