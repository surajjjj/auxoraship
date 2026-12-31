<?php

namespace App\Modules\Platform\Http;

use App\Models\Notification;
use App\Models\Tenant;
use App\Models\UserMfaMethod;
use App\Modules\Connectors\Vault;
use App\Modules\Platform\Access;
use App\Modules\Platform\Totp;
use App\Modules\Prepaid\Rules;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Problem;
use App\Support\Settings;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

final class MeController
{
    public function show()
    {
        $u = Auth::user();
        $a = Access::forUser($u->id);
        $t = Tenant::findOrFail(Tenancy::require());

        return response()->json([
            'user' => ['id' => $u->id, 'full_name' => $u->full_name, 'email' => $u->email, 'is_platform_admin' => $u->is_platform_admin,
                'mfa_on' => $u->userMfaMethods()->where('type', 'totp')->whereNotNull('confirmed_at')->exists()],
            'company' => ['id' => $t->id, 'name' => $t->name, 'currency' => $t->currency, 'timezone' => $t->timezone],
            'scopes' => $a['scopes'] === ['*'] ? array_keys(Access::SCOPES) : $a['scopes'],
            'roles' => $a['roles'], 'must_enable_mfa' => $a['must_enable_mfa'],
            'unread' => Notification::where('user_id', $u->id)->where('channel', 'in_app')->where('status', '!=', 'read')->count(),
            'wallet_on' => Rules::on(),
            'test_courier_enabled' => (bool) config('auxoraship.test_courier_enabled'),
        ]);
    }

    public function settings()
    {
        $t = Tenant::findOrFail(Tenancy::require());

        return response()->json($t->only('name', 'legal_name', 'gstin', 'pan', 'timezone', 'currency') + ['settings' => Settings::all()]);
    }

    public function saveSettings(Request $r)
    {
        $d = $r->validate([
            'name' => 'sometimes|required|string|max:120', 'legal_name' => 'nullable|string|max:200',
            'gstin' => ['nullable', 'regex:/^\d{2}[A-Z]{5}\d{4}[A-Z][A-Z\d]Z[A-Z\d]$/'], 'pan' => ['nullable', 'regex:/^[A-Z]{5}\d{4}[A-Z]$/'],
            'timezone' => 'sometimes|required|timezone', 'settings' => 'sometimes|array',
            'settings.score_weights.*' => 'integer|min:0|max:100', 'settings.weight_tolerance_g' => 'integer|min:0|max:5000',
            'settings.default_package.*' => 'integer|min:1|max:1000000', 'settings.label_size' => 'in:A6,A4', 'settings.invoice_prefix' => 'string|max:10|regex:/^[A-Z0-9-]+$/',
            'settings.low_stock_at' => 'integer|min:0', 'settings.ndr_respond_hours' => 'integer|min:1|max:168', 'settings.hold_risky_cod' => 'boolean',
            'settings.cod_confirm.mode' => 'in:off,risky,all', 'settings.cod_confirm.min_minor' => 'integer|min:0', 'settings.cod_confirm.hours' => 'integer|min:1|max:168', 'settings.cod_confirm.no_answer' => 'in:hold,cancel',
            'settings.risky_cod_score' => 'numeric|min:0|max:1', 'settings.sync_to_channel' => 'boolean', 'settings.notify_buyer.*' => 'boolean', 'settings.notify_sms.*' => 'boolean', 'settings.notify_whatsapp.*' => 'boolean',
            'settings.export.iec' => ['nullable', 'regex:/^[A-Z0-9]{10}$/'], 'settings.export.terms' => 'in:DAP,DDP', 'settings.export.lut' => 'nullable|string|max:40',
            'settings.brand.support_email' => 'nullable|email', 'settings.brand.support_phone' => 'nullable|string|max:20', 'settings.cod_remit_days' => 'integer|min:1|max:60',
        ], ['settings.export.iec.regex' => 'An IEC has 10 letters or digits.', 'gstin.regex' => 'This is not a valid GSTIN.', 'pan.regex' => 'This is not a valid PAN.']);
        $t = Tenant::findOrFail(Tenancy::require());
        if (isset($d['settings'])) {
            $d['settings'] = array_replace_recursive($t->settings ?? [], array_intersect_key($d['settings'], Settings::DEFAULTS));
        }
        $t->fill($d);
        Audit::save('settings.updated', $t);
        Settings::forget();

        return $this->settings();
    }

    public function changePassword(Request $r)
    {
        $d = $r->validate(['current' => 'required|string', 'password' => ['required', 'string', Password::min(10)->letters()->numbers()]]);
        $u = Auth::user();
        if (! Hash::check($d['current'], $u->password_hash)) {
            throw Problem::invalid('current', 'The current password is not right.');
        }
        $u->update(['password_hash' => Hash::make($d['password'])]);
        DB::table('sessions')->where('user_id', $u->id)->where('id', '!=', $r->session()->getId())->delete();
        Audit::log('user.password_changed', $u);

        return response()->json(['ok' => true]);
    }

    public function mfaStart()
    {
        $u = Auth::user();
        if ($u->userMfaMethods()->where('type', 'totp')->whereNotNull('confirmed_at')->exists()) {
            throw Problem::conflict('mfa_on', 'Two-step sign-in is already on.');
        }
        $secret = Totp::secret();
        UserMfaMethod::where('user_id', $u->id)->whereNull('confirmed_at')->delete();
        UserMfaMethod::create(['user_id' => $u->id, 'type' => 'totp', 'secret_ciphertext' => Vault::sealForUser($u->id, $secret)]);

        return response()->json(['secret' => $secret, 'uri' => 'otpauth://totp/Auxoraship:'.rawurlencode($u->email).'?secret='.$secret.'&issuer=Auxoraship']);
    }

    public function mfaConfirm(Request $r)
    {
        $d = $r->validate(['code' => 'required|digits:6']);
        $u = Auth::user();
        $m = UserMfaMethod::where('user_id', $u->id)->where('type', 'totp')->whereNull('confirmed_at')->first() ?? throw Problem::notFound('Setup');
        if (! Totp::verify(Vault::openForUser($u->id, $m->secret_ciphertext), $d['code'])) {
            throw Problem::invalid('code', 'This code is not right. Check the time on your phone.');
        }
        $m->update(['confirmed_at' => now()]);
        $codes = array_map(fn () => strtolower(Str::random(5).'-'.Str::random(5)), range(1, 8));
        UserMfaMethod::where('user_id', $u->id)->where('type', 'recovery_codes')->delete();
        UserMfaMethod::create(['user_id' => $u->id, 'type' => 'recovery_codes', 'confirmed_at' => now(),
            'secret_ciphertext' => Vault::sealForUser($u->id, json_encode(array_map(fn ($c) => hash('sha256', str_replace('-', '', $c)), $codes)))]);
        Audit::log('user.mfa_enabled', $u);

        return response()->json(['recovery_codes' => $codes]);
    }

    public function mfaDisable(Request $r)
    {
        $d = $r->validate(['password' => 'required|string']);
        $u = Auth::user();
        if (! Hash::check($d['password'], $u->password_hash)) {
            throw Problem::invalid('password', 'The password is not right.');
        }
        UserMfaMethod::where('user_id', $u->id)->delete();
        Audit::log('user.mfa_disabled', $u);

        return response()->json(['ok' => true]);
    }

    public function notifications()
    {
        $q = Notification::where('user_id', Auth::id())->where('channel', 'in_app');
        $items = (clone $q)->latest()->limit(30)->get(['id', 'purpose', 'status', 'error', 'shipment_id', 'body', 'link', 'created_at']);

        return response()->json(['data' => $items]);
    }

    public function readNotifications()
    {
        Notification::where('user_id', Auth::id())->where('channel', 'in_app')->update(['status' => 'read']);

        return response()->json(['ok' => true]);
    }

    public function platformTenants()
    {
        $this->platformAdmin();

        return response()->json(['data' => DB::select('select * from platform_overview()')]);
    }

    public function platformStatus(Request $r, string $id)
    {
        $this->platformAdmin();
        $d = $r->validate(['status' => 'required|in:trial,active,past_due,suspended,closed']);
        DB::select('select set_tenant_status(?, ?)', [$id, $d['status']]);
        Tenancy::run($id, fn () => Audit::log('tenant.status_changed', null, null, $d));

        return response()->json(['ok' => true]);
    }

    private function platformAdmin(): void
    {
        $u = Auth::user() ?? throw new Problem(401, 'unauthenticated', 'Sign in first.');
        if (! $u->is_platform_admin) {
            throw new Problem(403, 'missing_permission', 'Only Auxoraship staff can see this.');
        }
        Actor::become(new Actor('support', $u->id));
    }
}
