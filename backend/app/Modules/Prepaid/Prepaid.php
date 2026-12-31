<?php

namespace App\Modules\Prepaid;

use App\Models\BookingAttempt;
use App\Models\PrepaidEntry;
use App\Models\PrepaidHold;
use App\Models\PrepaidWallet;
use App\Models\RateQuote;
use App\Models\Shipment;
use App\Modules\Events\Outbox;
use App\Support\Problem;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * The prepaid wallet of the current company. Before a booking the price is kept aside; it is taken only when the
 * courier confirms, and given back when the courier refuses. While the courier's answer is unclear it stays aside.
 */
final class Prepaid
{
    public static function wallet(bool $lock = false): PrepaidWallet
    {
        DB::table('prepaid_wallets')->insertOrIgnore(['tenant_id' => Tenancy::require()]);

        return PrepaidWallet::query()->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
    }

    public static function held(): int
    {
        return (int) PrepaidHold::where('status', 'open')->sum('amount_minor');
    }

    /** What the panel needs beside a price. Null while the wallet is switched off. */
    public static function summary(): ?array
    {
        $r = Rules::get();
        if (! $r['enabled']) {
            return null;
        }
        $w = self::wallet();
        $held = self::held();

        return ['mode' => $w->mode, 'balance_minor' => $w->balance_minor, 'held_minor' => $held, 'available_minor' => $w->balance_minor - $held, 'low_balance_minor' => $w->low_balance_minor];
    }

    /** Called inside the transaction that starts the booking. Test shipments cost nothing. */
    public static function reserve(Shipment $s, BookingAttempt $a, RateQuote $q): void
    {
        $r = Rules::get();
        if (! $r['enabled'] || $s->is_test) {
            return;
        }
        $w = self::wallet(true);
        if ($q->currency !== 'INR') {
            throw Problem::conflict('wallet_currency', "The wallet is in rupees, and this price is in {$q->currency}. This courier cannot be booked from the wallet yet.");
        }
        $p = Rules::price($r, $q->total_minor);
        $free = $w->balance_minor - self::held();
        if ($w->mode === 'prepaid' && $p['total_minor'] > $free) {
            throw Problem::conflict('wallet_low', 'This shipment costs '.self::rupees($p['total_minor']).' and your wallet has '.self::rupees($free).'. Recharge the wallet, then book again.');
        }
        PrepaidHold::create(['shipment_id' => $s->id, 'booking_attempt_id' => $a->id, 'amount_minor' => $p['total_minor'], 'price' => $p + ['rate_quote_id' => $q->id]]);
    }

    /** The courier gave an AWB: now the money is taken. */
    public static function charge(Shipment $s, BookingAttempt $a): void
    {
        self::wallet(true);
        $h = PrepaidHold::where('booking_attempt_id', $a->id)->where('status', 'open')->first();
        if (! $h) {
            return;
        }
        $h->update(['status' => 'charged']);
        self::post("shipment:{$s->id}", 'shipment', -$h->amount_minor, ['shipment_id' => $s->id, 'memo' => $s->number]);
    }

    public static function release(BookingAttempt $a): void
    {
        PrepaidHold::where('booking_attempt_id', $a->id)->where('status', 'open')->update(['status' => 'released']);
    }

    /** The courier confirmed the cancellation. */
    public static function cancelled(Shipment $s): void
    {
        $e = PrepaidEntry::where('entry_key', "shipment:{$s->id}")->first();
        if ($e && Rules::get()['cancel'] === 'refund') {
            self::post("shipment:{$s->id}:cancel", 'shipment_refund', -$e->amount_minor, ['shipment_id' => $s->id, 'memo' => "{$s->number} cancelled"]);
        }
    }

    /** The parcel is on its way back already, so this may take the balance below zero. New bookings then wait for a recharge. */
    public static function rto(Shipment $s, int $courierTotal, string $currency): void
    {
        $r = Rules::get();
        // Only shipments that were paid from the wallet pay their way back from it.
        if ($currency !== 'INR' || $r['basis'] === 'fee_only' || ! in_array($r['rto'], ['courier', 'courier_plus'], true) || ! PrepaidEntry::where('entry_key', "shipment:{$s->id}")->exists()) {
            return;
        }
        self::post("rto:{$s->id}", 'rto', -Rules::price($r, $courierTotal, $r['rto'] === 'courier_plus')['total_minor'], ['shipment_id' => $s->id, 'memo' => "RTO of {$s->number}"]);
    }

    /** Writes one entry. The same key never counts twice. */
    public static function post(string $key, string $type, int $amount, array $more = []): ?PrepaidEntry
    {
        if ($amount === 0) {
            return null;
        }

        return DB::transaction(function () use ($key, $type, $amount, $more) {
            $w = self::wallet(true);
            if ($old = PrepaidEntry::where('entry_key', $key)->first()) {
                return $old;
            }
            // The database works out the real balance; this value is replaced there.
            $e = PrepaidEntry::create(['entry_key' => $key, 'type' => $type, 'amount_minor' => $amount, 'balance_after_minor' => 0] + $more)->refresh();
            if ($w->low_balance_minor !== null && $w->balance_minor >= $w->low_balance_minor && $e->balance_after_minor < $w->low_balance_minor) {
                Outbox::emit('wallet.low_balance', $w, ['label' => 'Your Auxoraship', 'balance_minor' => $e->balance_after_minor, 'currency' => 'INR']);
            }

            return $e;
        });
    }

    /** A prepaid company pays by these prices, so it must not write them itself. */
    public static function guardPrices(): void
    {
        $r = Rules::get();
        if ($r['enabled'] && $r['basis'] === 'courier_rate' && self::wallet()->mode === 'prepaid') {
            throw new Problem(403, 'prices_by_auxoraship', 'Your shipments are paid from the wallet, so Auxoraship sets the courier prices.');
        }
    }

    public static function rupees(int $minor): string
    {
        return ($minor < 0 ? '-' : '').'₹'.number_format(abs($minor) / 100, 2);
    }
}
