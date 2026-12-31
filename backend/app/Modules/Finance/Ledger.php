<?php

namespace App\Modules\Finance;

use App\Models\IntegrationAccount;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerJournal;
use App\Support\Actor;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/** Double-entry ledger. Journals are never changed; a mistake is undone by a reversal. Positive amounts are debits. */
final class Ledger
{
    public const ACCOUNTS = [
        '1100' => ['COD due from couriers', 'asset'], '1200' => ['Bank', 'asset'], '1300' => ['Courier wallet', 'asset'], '1400' => ['GST input credit', 'asset'],
        '2100' => ['Courier bills to pay', 'liability'], '2110' => ['Freight not billed yet', 'liability'],
        '4100' => ['Cash on delivery sales', 'income'],
        '5100' => ['Freight', 'expense'], '5200' => ['Courier deductions', 'expense'], '5300' => ['Refunds to buyers', 'expense'],
    ];

    public static function seedAccounts(string $currency = 'INR'): void
    {
        foreach (self::ACCOUNTS as $code => [$name, $type]) {
            LedgerAccount::firstOrCreate(['code' => $code, 'currency' => $currency], ['name' => $name, 'type' => $type]);
        }
    }

    /** Wallets have one ledger account for each courier account. */
    public static function account(string $code, ?IntegrationAccount $a = null, string $currency = 'INR'): LedgerAccount
    {
        [$name, $type] = self::ACCOUNTS[$code];
        $full = $a ? $code.'-'.substr(str_replace('-', '', $a->id), -8) : $code;

        return LedgerAccount::firstOrCreate(['code' => $full, 'currency' => $currency], ['name' => $a ? "$name: {$a->label}" : $name, 'type' => $type, 'integration_account_id' => $a?->id]);
    }

    /**
     * @param  array<string, int>  $lines  account code => amount
     *
     * The posting key makes each money event happen only once.
     */
    public static function post(string $key, string $type, array $lines, string $sourceType, ?string $sourceId, string $currency = 'INR', ?string $memo = null, ?LedgerJournal $reverses = null): ?LedgerJournal
    {
        $lines = array_filter($lines);
        if (! $lines) {
            return null;
        }
        if (array_sum($lines) !== 0) {
            throw new \LogicException("Journal $key does not add up to zero.");
        }

        return DB::transaction(function () use ($key, $type, $lines, $sourceType, $sourceId, $currency, $memo, $reverses) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 1))', [Tenancy::require().$key]);
            if ($old = LedgerJournal::where('posting_key', $key)->first()) {
                return $old;
            }
            $j = LedgerJournal::create(['posting_key' => $key, 'type' => $type, 'currency' => $currency, 'occurred_at' => now(), 'source_type' => $sourceType, 'source_id' => $sourceId, 'memo' => $memo, 'reverses_journal_id' => $reverses?->id, 'created_by' => Actor::current()->userId()]);
            foreach ($lines as $code => $amount) {
                $account = LedgerAccount::where('code', (string) $code)->where('currency', $currency)->first() ?? self::account((string) $code, null, $currency);
                LedgerEntry::create(['journal_id' => $j->id, 'account_id' => $account->id, 'currency' => $currency, 'amount_minor' => $amount]);
            }

            return $j;
        });
    }

    public static function reverse(string $key, string $memo): ?LedgerJournal
    {
        $j = LedgerJournal::where('posting_key', $key)->first();
        if (! $j) {
            return null;
        }
        $lines = [];
        foreach (LedgerEntry::where('journal_id', $j->id)->get() as $e) {
            $code = LedgerAccount::findOrFail($e->account_id)->code;
            $lines[$code] = ($lines[$code] ?? 0) - $e->amount_minor;
        }

        return self::post("reversal:$key", 'reversal', $lines, $j->source_type, $j->source_id, $j->currency, $memo, $j);
    }

    public static function balance(string $accountId): int
    {
        return (int) LedgerEntry::where('account_id', $accountId)->sum('amount_minor');
    }
}
