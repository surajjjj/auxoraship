<?php

namespace App\Modules\Prepaid\Http;

use App\Models\PrepaidEntry;
use App\Models\PrepaidRecharge;
use App\Models\Shipment;
use App\Modules\Prepaid\Prepaid;
use App\Modules\Prepaid\Razorpay;
use App\Modules\Prepaid\Recharges;
use App\Modules\Prepaid\Rules;
use App\Support\Audit;
use App\Support\Listing;
use App\Support\Problem;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The wallet as the company sees it. */
final class WalletController
{
    public function show()
    {
        $r = Rules::get();

        return response()->json(['wallet' => Prepaid::summary(), 'online' => (bool) Razorpay::keys(), 'test_mode' => Razorpay::present()['test_mode'], 'min_recharge_minor' => $r['min_recharge_minor'],
            'rules' => array_intersect_key($r, array_flip(['basis', 'rto', 'cancel']))]);
    }

    public function update(Request $r)
    {
        $w = Prepaid::wallet();
        $w->fill($r->validate(['low_balance_minor' => 'present|nullable|integer|min:0|max:100000000000']));
        Audit::save('wallet.alert_changed', $w);

        return $this->show();
    }

    public function entries(Request $r)
    {
        return self::list($r);
    }

    public static function list(Request $r)
    {
        $q = Listing::dates($r, Listing::filter($r, PrepaidEntry::query(), ['type']), 'prepaid_entries.created_at', 'created');
        if ($s = trim((string) $r->query('q'))) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($x) => $x->where('memo', 'ilike', $like)->orWhere('bank_reference', 'ilike', $like)->orWhereIn('shipment_id', DB::table('awbs')->where('tenant_id', Tenancy::require())->where('awb_number', 'ilike', $like)->select('shipment_id')));
        }

        return Listing::page($r, $q, function (PrepaidEntry $e) {
            $s = $e->shipment_id ? Shipment::with('awbs')->find($e->shipment_id) : null;

            return $e->only('id', 'type', 'amount_minor', 'balance_after_minor', 'shipment_id', 'memo', 'bank_reference', 'created_at') + ['shipment_number' => $s?->number, 'awb_number' => $s?->awbs->firstWhere('is_primary', true)?->awb_number];
        });
    }

    private static function recharge(PrepaidRecharge $x): array
    {
        return $x->only('id', 'number', 'amount_minor', 'status', 'provider_order_id', 'provider_payment_id', 'error', 'paid_at', 'created_at');
    }

    public function recharges(Request $r)
    {
        return Listing::page($r, Listing::filter($r, PrepaidRecharge::query(), ['status']), self::recharge(...));
    }

    public function start(Request $r)
    {
        $d = $r->validate(['amount_minor' => 'required|integer|min:100|max:100000000000']);

        return response()->json(self::recharge(Recharges::start($d['amount_minor'])), 201);
    }

    /** For the payment page. The key ID is public; the secret never leaves the server. */
    public function showRecharge(string $id)
    {
        return response()->json(self::recharge(PrepaidRecharge::findOrFail($id)) + ['key_id' => Razorpay::keys()['key_id'] ?? null, 'test_mode' => Razorpay::present()['test_mode']]);
    }

    /** With the signature of the payment page, or without it to only look again. */
    public function confirm(Request $r, string $id)
    {
        $d = $r->validate(['razorpay_payment_id' => 'nullable|string|max:100', 'razorpay_signature' => 'required_with:razorpay_payment_id|nullable|string|max:200']);
        $x = PrepaidRecharge::findOrFail($id);
        if (($d['razorpay_payment_id'] ?? null) && ! Razorpay::signed("{$x->provider_order_id}|{$d['razorpay_payment_id']}", $d['razorpay_signature'], Razorpay::keys()['key_secret'] ?? null)) {
            throw Problem::invalid('razorpay_signature', 'This payment confirmation is not from Razorpay.');
        }

        return response()->json(self::recharge(Recharges::settle($x)));
    }

    /** Razorpay calls this. A wrong signature is refused; a failed check answers with an error, so Razorpay sends it again. */
    public function webhook(Request $r)
    {
        if (! Razorpay::signed($r->getContent(), $r->header('X-Razorpay-Signature'), Razorpay::keys()['webhook_secret'] ?? null)) {
            throw new Problem(401, 'bad_signature', 'The signature is not valid.');
        }
        $order = $r->json('payload.payment.entity.order_id') ?? $r->json('payload.order.entity.id');
        $tenant = is_string($order) ? DB::selectOne('select prepaid_order_tenant(?) as id', [$order])->id : null;
        if ($tenant && in_array($r->json('event'), ['order.paid', 'payment.captured'], true)) {
            Tenancy::run($tenant, fn () => Recharges::settle(PrepaidRecharge::where('provider_order_id', $order)->firstOrFail()));
        }

        return response()->json(['ok' => true]);
    }
}
