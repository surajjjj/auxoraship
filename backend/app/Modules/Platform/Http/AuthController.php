<?php

namespace App\Modules\Platform\Http;

use App\Models\Membership;
use App\Models\MembershipInvite;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\User;
use App\Models\UserMfaMethod;
use App\Modules\Connectors\Vault;
use App\Modules\Platform\TenantSetup;
use App\Modules\Platform\Totp;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Problem;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

final class AuthController
{
    public function config()
    {
        return response()->json([
            'signup_enabled' => (bool) config('auxoraship.signup_enabled'),
            'email_connected' => ! in_array(config('mail.default'), ['log', 'array'], true),
        ]);
    }

    public function register(Request $r, TenantSetup $setup)
    {
        if (! config('auxoraship.signup_enabled')) {
            throw new Problem(403, 'signup_closed', 'New companies cannot sign up right now.');
        }
        $d = $r->validate([
            'full_name' => 'required|string|max:120', 'company' => 'required|string|max:120',
            'email' => 'required|email:rfc|max:190', 'phone' => 'nullable|string|max:20',
            'password' => ['required', 'string', 'max:200', self::password()],
        ]);
        if (User::whereRaw('lower(email) = ?', [strtolower($d['email'])])->exists()) {
            throw Problem::invalid('email', 'An account with this email already exists. Sign in instead.', 'duplicate');
        }
        $user = User::create(['email' => strtolower($d['email']), 'full_name' => $d['full_name'], 'phone' => $d['phone'] ?? null, 'password_hash' => Hash::make($d['password'])]);
        $tenant = $setup->create($d['company'], $user);
        $this->start($r, $user, $tenant);

        return response()->json(['next' => 'panel'], 201);
    }

    public function login(Request $r)
    {
        $d = $r->validate(['email' => 'required|string|max:190', 'password' => 'required|string|max:200']);
        $key = 'login:'.sha1(strtolower($d['email']));
        if (RateLimiter::tooManyAttempts($key, 8)) {
            throw new Problem(429, 'rate_limited', 'Too many wrong attempts. Wait '.ceil(RateLimiter::availableIn($key) / 60).' minutes.');
        }
        $user = User::whereRaw('lower(email) = ?', [strtolower($d['email'])])->first();
        // The same work is done for an unknown email, so timing does not reveal who has an account.
        $ok = Hash::check($d['password'], $user?->password_hash ?? '$2y$12$zGN9ov3FEUKv8YeQpJVi3.nE6R5tQqHqM8g5Zr5DnjYfV2oUuVB1W');
        if (! $ok || ! $user || $user->status !== 'active') {
            RateLimiter::hit($key, 900);
            throw new Problem(401, 'wrong_login', 'The email or password is not right.');
        }
        RateLimiter::clear($key);
        if (UserMfaMethod::where('user_id', $user->id)->where('type', 'totp')->whereNotNull('confirmed_at')->exists()) {
            $r->session()->regenerate();
            $r->session()->put('mfa_user', $user->id);

            return response()->json(['next' => 'mfa']);
        }

        return $this->finish($r, $user);
    }

    public function mfa(Request $r)
    {
        $d = $r->validate(['code' => 'required|string|max:20']);
        $user = User::find($r->session()->get('mfa_user')) ?? throw new Problem(401, 'unauthenticated', 'Sign in again.');
        $key = 'mfa:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 6)) {
            throw new Problem(429, 'rate_limited', 'Too many wrong codes. Try again in 15 minutes.');
        }
        if (! self::checkMfa($user, $d['code'])) {
            RateLimiter::hit($key, 900);
            throw Problem::invalid('code', 'This code is not right.');
        }
        RateLimiter::clear($key);

        return $this->finish($r, $user);
    }

    public static function checkMfa(User $user, string $code): bool
    {
        $code = strtolower(preg_replace('/[\s-]/', '', $code));
        foreach ($user->userMfaMethods()->whereNotNull('confirmed_at')->get() as $m) {
            $secret = Vault::openForUser($user->id, $m->secret_ciphertext);
            if ($m->type === 'totp' && preg_match('/^\d{6}$/', $code)) {
                $step = Totp::verify($secret, $code, (int) Cache::get('totp:'.$m->id, 0));
                if ($step) {
                    Cache::put('totp:'.$m->id, $step, 300);
                    $m->update(['last_used_at' => now()]);

                    return true;
                }
            }
            if ($m->type === 'recovery_codes') {
                $left = json_decode($secret, true);
                $hash = hash('sha256', $code);
                if (in_array($hash, $left, true)) {
                    $m->update(['secret_ciphertext' => Vault::sealForUser($user->id, json_encode(array_values(array_diff($left, [$hash])))), 'last_used_at' => now()]);

                    return true;
                }
            }
        }

        return false;
    }

    private function finish(Request $r, User $user)
    {
        $companies = DB::select('select tenant_id, tenant_name from tenants_for_user(?)', [$user->id]);
        $this->start($r, $user, count($companies) === 1 ? $companies[0]->tenant_id : null);

        return response()->json(['next' => count($companies) === 1 ? 'panel' : 'choose_company']);
    }

    private function start(Request $r, User $user, ?string $tenant): void
    {
        Auth::login($user);
        $r->session()->regenerate();
        $r->session()->forget('mfa_user');
        $r->session()->put('tenant_id', $tenant);
        $user->update(['last_login_at' => now()]);
        if ($tenant) {
            Actor::become(new Actor('user', $user->id));
            Tenancy::run($tenant, fn () => Audit::log('user.signed_in', $user));
        }
    }

    public function logout(Request $r)
    {
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    public function companies()
    {
        $user = Auth::user() ?? throw new Problem(401, 'unauthenticated', 'Sign in first.');

        return response()->json(['data' => array_map(fn ($x) => ['id' => $x->tenant_id, 'name' => $x->tenant_name], DB::select('select tenant_id, tenant_name from tenants_for_user(?)', [$user->id]))]);
    }

    public function switch(Request $r, TenantSetup $setup)
    {
        $user = Auth::user() ?? throw new Problem(401, 'unauthenticated', 'Sign in first.');
        $d = $r->validate(['id' => 'required_without:new_name|uuid', 'new_name' => 'nullable|string|max:120']);
        if (! empty($d['new_name'])) {
            if (! config('auxoraship.signup_enabled')) {
                throw new Problem(403, 'signup_closed', 'New companies cannot be created right now.');
            }
            $id = $setup->create($d['new_name'], $user);
        } else {
            $id = collect(DB::select('select tenant_id from tenants_for_user(?)', [$user->id]))->firstWhere('tenant_id', $d['id'])?->tenant_id
                ?? throw Problem::notFound('Company');
        }
        $r->session()->put('tenant_id', $id);

        return response()->json(['ok' => true]);
    }

    public function forgot(Request $r)
    {
        $d = $r->validate(['email' => 'required|string|max:190']);
        $user = User::whereRaw('lower(email) = ?', [strtolower($d['email'])])->first();
        if ($user) {
            $token = Str::random(48);
            DB::table('password_reset_tokens')->upsert(['email' => $user->email, 'token' => hash('sha256', $token), 'created_at' => now()], 'email');
            $link = config('auxoraship.panel_url').'/reset?token='.$token.'&email='.urlencode($user->email);
            Mail::raw("Reset your Auxoraship password here. The link works for 60 minutes.\n\n$link\n\nIf you did not ask for this, ignore this mail.", fn ($m) => $m->to($user->email)->subject('Reset your Auxoraship password'));
        }

        return response()->json(['message' => 'If this email has an account, a reset link is on its way.']);
    }

    public function reset(Request $r)
    {
        $d = $r->validate(['email' => 'required|string', 'token' => 'required|string', 'password' => ['required', 'string', 'max:200', self::password()]]);
        $row = DB::table('password_reset_tokens')->where('email', strtolower($d['email']))->where('created_at', '>', now()->subHour())->first();
        if (! $row || ! hash_equals($row->token, hash('sha256', $d['token']))) {
            throw Problem::invalid('token', 'This link has expired. Ask for a new one.');
        }
        $user = User::where('email', strtolower($d['email']))->firstOrFail();
        $user->update(['password_hash' => Hash::make($d['password'])]);
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        DB::table('sessions')->where('user_id', $user->id)->delete();

        return response()->json(['ok' => true]);
    }

    public function invite(string $token)
    {
        $row = DB::selectOne('select * from resolve_invite(?)', [hash('sha256', $token)]) ?? throw Problem::notFound('Invitation');

        return response()->json(['company' => $row->tenant_name, 'email' => $row->email, 'has_account' => User::whereRaw('lower(email) = ?', [strtolower($row->email)])->exists()]);
    }

    public function acceptInvite(Request $r)
    {
        $d = $r->validate(['token' => 'required|string', 'full_name' => 'nullable|string|max:120', 'password' => 'required|string|max:200']);
        $row = DB::selectOne('select * from resolve_invite(?)', [hash('sha256', $d['token'])]) ?? throw Problem::notFound('Invitation');
        $user = User::whereRaw('lower(email) = ?', [strtolower($row->email)])->first();
        if ($user) {
            if (! Hash::check($d['password'], $user->password_hash)) {
                throw Problem::invalid('password', 'Enter the password of your existing Auxoraship account.');
            }
        } else {
            $r->validate(['full_name' => 'required', 'password' => [self::password()]]);
            $user = User::create(['email' => strtolower($row->email), 'full_name' => $d['full_name'], 'password_hash' => Hash::make($d['password']), 'email_verified_at' => now()]);
        }
        Tenancy::run($row->tenant_id, function () use ($row, $user) {
            DB::transaction(function () use ($row, $user) {
                $invite = MembershipInvite::lockForUpdate()->findOrFail($row->invite_id);
                $m = Membership::updateOrCreate(['user_id' => $user->id], ['status' => 'active', 'joined_at' => now(), 'invited_by' => $invite->invited_by]);
                MembershipRole::where('membership_id', $m->id)->delete();
                MembershipRole::create(['membership_id' => $m->id, 'role_id' => Role::where('code', $invite->role_code)->firstOrFail()->id]);
                $invite->update(['accepted_at' => now()]);
            });
        });
        if (UserMfaMethod::where('user_id', $user->id)->where('type', 'totp')->whereNotNull('confirmed_at')->exists()) {
            return response()->json(['next' => 'login']);
        }
        $this->start($r, $user, $row->tenant_id);

        return response()->json(['next' => 'panel']);
    }

    private static function password(): Password
    {
        return Password::min(10)->letters()->numbers();
    }
}
