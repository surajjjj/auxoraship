<?php

namespace App\Modules\Prepaid\Http;

use App\Models\Awb;
use App\Models\PrepaidEntry;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\Platform\Access;
use App\Modules\Prepaid\Prepaid;
use App\Modules\Prepaid\Razorpay;
use App\Modules\Prepaid\Rules;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Problem;
use App\Support\Tenancy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** For the super admin: rules, Razorpay keys and the wallets of all companies. */
final class PlatformWalletController
{
    /** kind => [type, sign, the wallet entry needs a shipment] */
    private const KINDS = ['bank_recharge' => ['recharge', 1, false], 'extra_weight' => ['extra_weight', -1, true], 'rto' => ['rto', -1, true], 'add' => ['correction', 1, false], 'take' => ['correction', -1, false], 'payout' => ['payout', -1, false]];

    private function staff(bool $write = false): User
    {
        $u = Access::staff($write);
        Actor::become(new Actor('support', $u->id));

        return $u;
    }

    public function show()
    {
        $this->staff();
        $r = Rules::get();

        return response()->json(['rules' => $r, 'missing' => Rules::missing($r), 'razorpay' => Razorpay::present(), 'companies' => DB::select('select * from prepaid_overview()')]);
    }

    public function saveRules(Request $r)
    {
        $u = $this->staff(true);
        $d = $r->validate(['enabled' => 'required|boolean', 'basis' => 'nullable|in:courier_rate,fee_only', 'margin_bp' => 'nullable|integer|min:0|max:10000', 'margin_fixed_minor' => 'nullable|integer|min:0|max:10000000', 'gst_bp' => 'nullable|integer|min:0|max:5000',
            'rto' => 'nullable|in:courier,courier_plus,none', 'cancel' => 'nullable|in:refund,keep', 'min_recharge_minor' => 'nullable|integer|min:100|max:100000000']);
        Rules::save($d, $u->id);
        Log::notice('wallet rules saved', ['user' => $u->id] + $d);

        return $this->show();
    }

    public function saveRazorpay(Request $r)
    {
        $u = $this->staff(true);
        Razorpay::save($r->validate(['key_id' => ['required', 'string', 'regex:/^rzp_(test|live)_[A-Za-z0-9]+$/'], 'key_secret' => 'nullable|string|max:200', 'webhook_secret' => 'nullable|string|max:200'], ['key_id.regex' => 'A key ID starts with rzp_live_ or rzp_test_.']), $u->id);
        Log::notice('razorpay keys saved', ['user' => $u->id]);

        return $this->show();
    }

    public function removeRazorpay()
    {
        $u = $this->staff(true);
        Razorpay::remove();
        Log::notice('razorpay keys removed', ['user' => $u->id]);

        return $this->show();
    }

    /** @param \Closure(): mixed $work */
    private static function in(string $tenant, \Closure $work): mixed
    {
        return Tenancy::run($tenant, function () use ($tenant, $work) {
            Tenant::find($tenant) ?? throw Problem::notFound('Company');

            return $work();
        });
    }

    public function mode(Request $r, string $tenant)
    {
        $this->staff(true);
        $d = $r->validate(['mode' => 'required|in:prepaid,exempt']);
        self::in($tenant, function () use ($d) {
            $w = Prepaid::wallet();
            $w->fill($d);
            Audit::save('wallet.mode_changed', $w);
        });

        return response()->json(['ok' => true]);
    }

    public function entries(Request $r, string $tenant)
    {
        $this->staff();

        return self::in($tenant, fn () => WalletController::list($r));
    }

    /** Bank transfers and everything the software cannot know. An entry is never edited; a mistake gets an opposite one. */
    public function store(Request $r, string $tenant)
    {
        $u = $this->staff(true);
        $d = $r->validate(['kind' => 'required|in:'.implode(',', array_keys(self::KINDS)), 'amount_minor' => 'required|integer|min:1|max:100000000000', 'reference' => 'required|string|max:60', 'awb_number' => 'nullable|string|max:60', 'note' => 'required_unless:kind,bank_recharge|nullable|string|max:300'], ['note.required_unless' => 'Say why, the company sees it.']);
        [$type, $sign, $needsShipment] = self::KINDS[$d['kind']];
        $ref = strtoupper(preg_replace('/\s+/', '', $d['reference']));

        return self::in($tenant, fn () => DB::transaction(function () use ($d, $type, $sign, $needsShipment, $ref, $u) {
            $w = Prepaid::wallet(true);
            $s = null;
            if ($n = $d['awb_number'] ?? null) {
                $s = Shipment::where('number', $n)->first() ?? Shipment::find(Awb::where('awb_number', $n)->value('shipment_id')) ?? throw Problem::invalid('awb_number', 'This company has no shipment with this number.');
            } elseif ($needsShipment) {
                throw Problem::invalid('awb_number', 'Say which shipment this is for.');
            }
            // The automatic RTO charge and one typed in by hand must not both count.
            $key = $d['kind'] === 'rto' ? "rto:{$s->id}" : "manual:$type:$ref";
            if (PrepaidEntry::where('entry_key', $key)->exists()) {
                throw $d['kind'] === 'rto' ? Problem::conflict('rto_charged', 'The RTO of this shipment is already charged.') : Problem::invalid('reference', 'This reference is already used in this wallet.', 'duplicate');
            }
            if ($d['kind'] === 'payout' && $d['amount_minor'] > $w->balance_minor - Prepaid::held()) {
                throw Problem::invalid('amount_minor', 'The wallet does not have this much.');
            }
            $bank = $type === 'recharge' ? $ref : null;
            try {
                $e = Prepaid::post($key, $type, $sign * $d['amount_minor'], ['shipment_id' => $s?->id, 'bank_reference' => $bank, 'memo' => trim(($d['note'] ?? 'Bank transfer').($bank ? '' : " ($ref)")), 'created_by' => $u->id]);
            } catch (UniqueConstraintViolationException) {
                // The column is unique over all companies, also those this query may not see.
                throw Problem::invalid('reference', 'This bank reference is already credited to a company.', 'duplicate');
            }
            Audit::log('wallet.entry_by_staff', $w, null, array_intersect_key($d, array_flip(['kind', 'amount_minor', 'reference', 'awb_number', 'note'])));

            return response()->json($e->only('id', 'type', 'amount_minor', 'balance_after_minor'), 201);
        }));
    }
}
