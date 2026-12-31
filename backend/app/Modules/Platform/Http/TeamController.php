<?php

namespace App\Modules\Platform\Http;

use App\Models\ApiClient;
use App\Models\ApiKey;
use App\Models\ApiUsageDaily;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\DataRequest;
use App\Models\Membership;
use App\Models\MembershipInvite;
use App\Models\MembershipRole;
use App\Models\NotificationTemplate;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SavedView;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Modules\Notifications\Notifier;
use App\Modules\Notifications\Templates;
use App\Modules\Orders\OrderView;
use App\Modules\Platform\Access;
use App\Modules\Platform\Housekeeping;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Listing;
use App\Support\Phone;
use App\Support\Problem;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

final class TeamController
{
    // ---- People

    private static function member(Membership $m): array
    {
        return $m->only('id', 'user_id', 'status', 'warehouse_scope', 'joined_at') + ['full_name' => $m->user->full_name, 'email' => $m->user->email, 'last_login_at' => $m->user->last_login_at, 'mfa_required' => $m->user->mfa_required,
            'mfa_on' => $m->user->userMfaMethods()->where('type', 'totp')->whereNotNull('confirmed_at')->exists(), 'role' => Role::whereIn('id', $m->membershipRoles->pluck('role_id'))->first()?->only('id', 'code', 'name')];
    }

    public function members()
    {
        return response()->json(['data' => Membership::with('user', 'membershipRoles')->orderBy('created_at')->get()->map(self::member(...)),
            'invites' => MembershipInvite::whereNull('accepted_at')->where('expires_at', '>', now())->orderByDesc('created_at')->get(['id', 'email', 'role_code', 'expires_at', 'created_at'])]);
    }

    private static function mine(array $scopes): void
    {
        foreach ($scopes as $s) {
            if (! Actor::current()->can($s)) {
                throw new Problem(403, 'more_than_yours', "You cannot give the $s permission, because you do not have it.");
            }
        }
    }

    /** Only an owner can make or change another owner. */
    private static function guard(string $role, ?Membership $m = null): void
    {
        $me = Access::forUser((string) Auth::id());
        // Nobody can hand out a role that can do more than they can.
        $give = in_array($role, ['owner', 'admin'], true) ? array_keys(Access::SCOPES) : Permission::whereIn('id', RolePermission::whereIn('role_id', Role::where('code', $role)->select('id'))->select('permission_id'))->pluck('code')->all();
        self::mine($give);
        $owner = $m && Role::whereIn('id', $m->membershipRoles->pluck('role_id'))->where('code', 'owner')->exists();
        if (($role === 'owner' || $owner) && ! in_array('owner', $me['roles'], true)) {
            throw new Problem(403, 'owner_only', 'Only an owner can do this.');
        }
        if ($owner && $role !== 'owner') {
            $id = Role::where('code', 'owner')->value('id');
            if (MembershipRole::where('role_id', $id)->whereIn('membership_id', Membership::where('status', 'active')->where('id', '!=', $m->id)->select('id'))->doesntExist()) {
                throw Problem::conflict('last_owner', 'A company needs at least one owner. Make someone else an owner first.');
            }
        }
    }

    public function invite(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:200', 'role_code' => 'required|string|max:60']);
        $role = Role::where('code', $d['role_code'])->firstOrFail();
        self::guard($role->code);
        $email = strtolower($d['email']);
        if (Membership::where('status', 'active')->whereHas('user', fn ($q) => $q->whereRaw('lower(email) = ?', [$email]))->exists()) {
            throw Problem::invalid('email', 'This person is already in the team.', 'duplicate');
        }
        MembershipInvite::where('email', $email)->whereNull('accepted_at')->delete();
        $token = Str::random(48);
        $i = MembershipInvite::create(['email' => $email, 'role_code' => $role->code, 'token_hash' => hash('sha256', $token), 'invited_by' => Auth::id(), 'expires_at' => now()->addDays(7)]);
        Audit::log('team.invited', $i, null, ['email' => $email, 'role' => $role->code]);
        $link = rtrim(config('auxoraship.panel_url'), '/').'/invite/'.$token;
        $sent = false;
        if (Notifier::emailConnected()) {
            try {
                $company = Tenant::find(Tenancy::require())->name;
                Mail::raw("You are invited to work with $company on Auxoraship.\n\nOpen this link to join: $link\n\nThe link works for 7 days.", fn ($m) => $m->to($email)->subject("Join $company on Auxoraship"));
                $sent = true;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json($i->only('id', 'email', 'role_code', 'expires_at') + ['link' => $link, 'email_sent' => $sent], 201);
    }

    public function deleteInvite(string $id)
    {
        $i = MembershipInvite::whereNull('accepted_at')->findOrFail($id);
        Audit::log('team.invite_deleted', $i, ['email' => $i->email]);
        $i->delete();

        return response()->noContent();
    }

    public function updateMember(Request $r, string $id)
    {
        $d = $r->validate(['role_id' => 'sometimes|required|uuid', 'status' => 'sometimes|in:active,disabled', 'warehouse_scope' => 'nullable|array', 'warehouse_scope.*' => 'uuid', 'mfa_required' => 'sometimes|boolean']);
        $m = Membership::with('membershipRoles', 'user')->findOrFail($id);
        if ($m->user_id === Auth::id() && (isset($d['status']) || isset($d['role_id']))) {
            throw Problem::conflict('yourself', 'You cannot change your own role or access.');
        }
        $role = isset($d['role_id']) ? Role::findOrFail($d['role_id']) : null;
        self::guard(($d['status'] ?? '') === 'disabled' ? 'none' : ($role?->code ?? Role::whereIn('id', $m->membershipRoles->pluck('role_id'))->value('code') ?? 'none'), $m);
        DB::transaction(function () use ($m, $d, $role) {
            if ($role) {
                MembershipRole::where('membership_id', $m->id)->delete();
                MembershipRole::create(['membership_id' => $m->id, 'role_id' => $role->id]);
            }
            if (array_key_exists('warehouse_scope', $d)) {
                $m->warehouse_scope = Warehouse::whereIn('id', $d['warehouse_scope'] ?? [])->pluck('id')->all();
            }
            if (isset($d['status'])) {
                $m->status = $d['status'];
            }
            $m->save();
            if (isset($d['mfa_required'])) {
                $m->user->update(['mfa_required' => $d['mfa_required']]);
            }
            Audit::log('team.member_changed', $m, null, $d);
        });

        return response()->json(self::member($m->refresh()->load('user', 'membershipRoles')));
    }

    // ---- Roles

    public function roles()
    {
        $by = Permission::pluck('code', 'id');

        return response()->json(['scopes' => Access::SCOPES, 'data' => Role::orderByDesc('is_system')->orderBy('created_at')->get()->map(fn ($x) => $x->only('id', 'code', 'name', 'is_system') + ['scopes' => RolePermission::where('role_id', $x->id)->pluck('permission_id')->map(fn ($p) => $by[$p])->sort()->values(), 'members' => MembershipRole::where('role_id', $x->id)->count()])]);
    }

    public function saveRole(Request $r, ?string $id = null)
    {
        $d = $r->validate(['name' => 'required|string|max:80', 'scopes' => 'required|array|min:1', 'scopes.*' => 'in:'.implode(',', array_keys(Access::SCOPES))]);
        self::mine($d['scopes']);
        $x = $id ? Role::findOrFail($id) : new Role;
        if ($x->exists && in_array($x->code, ['owner', 'admin'], true)) {
            throw Problem::conflict('fixed_role', 'Owner and Admin always have every permission.');
        }
        DB::transaction(function () use ($x, $d) {
            $x->exists || $x->fill(['code' => Str::slug($d['name'], '_').'_'.Str::lower(Str::random(4)), 'is_system' => false]);
            $x->name = $d['name'];
            Audit::save($x->exists ? 'role.updated' : 'role.created', $x);
            RolePermission::where('role_id', $x->id)->delete();
            foreach (Permission::whereIn('code', $d['scopes'])->pluck('id') as $p) {
                RolePermission::create(['role_id' => $x->id, 'permission_id' => $p]);
            }
            Audit::log('role.permissions', $x, null, ['scopes' => $d['scopes']]);
        });

        return $this->roles();
    }

    public function deleteRole(string $id)
    {
        $x = Role::where('is_system', false)->findOrFail($id);
        if (MembershipRole::where('role_id', $id)->exists()) {
            throw Problem::conflict('role_in_use', 'People still have this role. Give them another role first.');
        }
        RolePermission::where('role_id', $id)->delete();
        Audit::log('role.deleted', $x, ['name' => $x->name]);
        $x->delete();

        return response()->noContent();
    }

    // ---- API clients and keys

    public function clients(Request $r)
    {
        return Listing::page($r, ApiClient::query(), fn ($c) => $c->only('id', 'name', 'environment', 'status', 'allowed_ips', 'rate_limit_per_minute', 'created_at') + ['keys' => ApiKey::where('api_client_id', $c->id)->orderByDesc('created_at')->get()->map(self::key(...))]);
    }

    public function saveClient(Request $r, ?string $id = null)
    {
        $d = $r->validate(['name' => 'required|string|max:120', 'environment' => ($id ? 'prohibited' : 'required|in:sandbox,live'), 'status' => 'in:active,disabled', 'allowed_ips' => 'nullable|array|max:50', 'allowed_ips.*' => ['string', function ($a, $v, $fail) {
            [$ip, $bits] = array_pad(explode('/', $v, 2), 2, null);
            if (! filter_var($ip, FILTER_VALIDATE_IP) || ($bits !== null && (! ctype_digit($bits) || $bits > (str_contains($ip, ':') ? 128 : 32)))) {
                $fail("\"$v\" is not an IP address or range.");
            }
        }], 'rate_limit_per_minute' => 'integer|min:1|max:1200']);
        $c = $id ? ApiClient::findOrFail($id) : new ApiClient(['created_by' => Actor::current()->userId()]);
        $c->fill($d);
        Audit::save($c->exists ? 'api_client.updated' : 'api_client.created', $c);

        return response()->json($c->refresh(), $id ? 200 : 201);
    }

    private static function key(ApiKey $k, ?string $plain = null): array
    {
        return $k->only('id', 'api_client_id', 'prefix', 'scopes', 'expires_at', 'last_used_at', 'revoked_at', 'created_at') + ($plain ? ['key' => $plain] : []);
    }

    public function keys(Request $r)
    {
        return Listing::page($r, Listing::filter($r, ApiKey::query(), ['api_client_id']), self::key(...));
    }

    public function storeKey(Request $r)
    {
        $d = $r->validate(['api_client_id' => 'required|uuid', 'scopes' => 'required|array|min:1', 'scopes.*' => 'in:'.implode(',', array_keys(Access::SCOPES)), 'expires_at' => 'nullable|date|after:now']);
        foreach ($d['scopes'] as $s) {
            if (! Actor::current()->can($s)) {
                throw Problem::invalid('scopes', "You cannot give a key the $s permission, because you do not have it.");
            }
        }
        $c = ApiClient::where('status', 'active')->findOrFail($d['api_client_id']);
        $prefix = 'ax_'.($c->environment === 'live' ? 'live' : 'test').'_'.strtolower(Str::random(12));
        $secret = Str::random(40);
        $k = ApiKey::create(['api_client_id' => $c->id, 'prefix' => $prefix, 'key_hash' => hash('sha256', $secret, true), 'scopes' => array_values(array_unique($d['scopes'])), 'expires_at' => $d['expires_at'] ?? null]);
        Audit::log('api_key.created', $k, null, ['prefix' => $prefix, 'scopes' => $d['scopes']]);

        return response()->json(self::key($k, "{$prefix}_$secret"), 201);
    }

    public function revokeKey(string $id)
    {
        $k = ApiKey::whereNull('revoked_at')->findOrFail($id);
        $k->update(['revoked_at' => now()]);
        Audit::log('api_key.revoked', $k, null, ['prefix' => $k->prefix]);

        return response()->noContent();
    }

    public function usage(Request $r)
    {
        return Listing::page($r, Listing::filter($r, ApiUsageDaily::query(), ['api_client_id']), fn ($u) => ['date' => $u->usage_date->toDateString()] + $u->only('route', 'api_client_id', 'request_count', 'error_count', 'p95_ms'), ['date' => 'usage_date', 'created_at' => 'created_at'], '-date');
    }

    public function audit(Request $r)
    {
        $q = Listing::filter($r, AuditLog::query(), ['action', 'actor_type', 'actor_id', 'subject_type', 'subject_id']);
        Listing::dates($r, $q, 'created_at', 'created');
        static $names = [];

        return Listing::page($r, $q, fn ($l) => $l->only('id', 'action', 'actor_type', 'actor_id', 'subject_type', 'subject_id', 'before_data', 'after_data', 'ip', 'request_id', 'created_at') + ['actor_name' => $l->actor_id ? ($names[$l->actor_id] ??= $l->actor_type === 'user' ? User::whereKey($l->actor_id)->value('full_name') : ($l->actor_type === 'api_client' ? ApiClient::whereKey($l->actor_id)->value('name') : null)) : null]);
    }

    // ---- Privacy requests

    public function dataRequests(Request $r)
    {
        return Listing::page($r, Listing::filter($r, DataRequest::with('customer'), ['status']), fn ($d) => $d->only('id', 'type', 'status', 'due_on', 'completed_at', 'note', 'created_at') + ['customer' => $d->customer?->only('id', 'name')]);
    }

    public function storeDataRequest(Request $r)
    {
        $d = $r->validate(['phone' => 'required|string|max:20', 'type' => 'required|in:access,correction,erasure', 'note' => 'nullable|string|max:1000']);
        $p = Phone::e164($d['phone']) ?? throw Problem::invalid('phone', 'This phone number is not valid.');
        $c = Customer::where('phone_hash', '\\x'.bin2hex(Phone::hash($p)))->first() ?? throw Problem::invalid('phone', 'No buyer has this phone number.');
        $x = new DataRequest(['customer_id' => $c->id, 'type' => $d['type'], 'due_on' => now()->addDays(30)->toDateString(), 'note' => $d['note'] ?? null]);
        Audit::save('data_request.created', $x);

        return response()->json($x->refresh(), 201);
    }

    public function closeDataRequest(Request $r, string $id)
    {
        $d = $r->validate(['status' => 'required|in:completed,rejected', 'note' => 'nullable|string|max:1000']);
        $x = DataRequest::whereIn('status', ['open', 'verified'])->findOrFail($id);
        if ($d['status'] === 'completed' && $x->type === 'erasure') {
            Housekeeping::erase($x);
        } else {
            $x->fill($d + ['completed_at' => now()]);
            Audit::save('data_request.'.$d['status'], $x);
        }

        return response()->json($x->refresh());
    }

    /** Everything stored about one buyer, for an access request. */
    public function buyerData(string $id)
    {
        $x = DataRequest::where('type', 'access')->findOrFail($id);
        $c = Customer::findOrFail($x->customer_id);
        Audit::log('data_request.exported', $x);

        return response()->json(['name' => $c->name, 'phone' => $c->phone_e164, 'email' => $c->email, 'orders' => Order::where('customer_id', $c->id)->with('orderAddresses', 'orderItems')->get()->map(fn ($o) => ['order_number' => $o->order_number, 'placed_at' => $o->placed_at, 'total_minor' => $o->total_minor, 'addresses' => $o->orderAddresses->map(fn ($a) => OrderView::address($a)), 'items' => $o->orderItems->map(fn ($i) => $i->only('name', 'quantity'))])], 200, ['Content-Disposition' => 'attachment; filename="buyer-data.json"']);
    }

    // ---- Saved views and message templates

    public function views(Request $r)
    {
        return response()->json(['data' => SavedView::where('screen', (string) $r->query('screen'))->where(fn ($q) => $q->where('user_id', Auth::id())->orWhere('is_shared', true))->orderBy('name')->get(['id', 'screen', 'name', 'definition', 'is_shared', 'user_id'])]);
    }

    public function storeView(Request $r)
    {
        $d = $r->validate(['screen' => 'required|string|max:40', 'name' => 'required|string|max:80', 'definition' => 'required|array', 'is_shared' => 'boolean']);

        return response()->json(SavedView::updateOrCreate(['user_id' => Auth::id(), 'screen' => $d['screen'], 'name' => $d['name']], $d)->refresh(), 201);
    }

    public function deleteView(string $id)
    {
        SavedView::where('user_id', Auth::id())->findOrFail($id)->delete();

        return response()->noContent();
    }

    public function templates()
    {
        Templates::seed(); // Companies from before SMS and WhatsApp get their texts here.

        return response()->json(['email_connected' => Notifier::account('email') || Notifier::emailConnected(), 'sms_connected' => (bool) Notifier::account('sms'), 'whatsapp_connected' => (bool) Notifier::account('whatsapp'), 'data' => NotificationTemplate::orderBy('channel')->orderBy('code')->get()]);
    }

    public function updateTemplate(Request $r, string $id)
    {
        $t = NotificationTemplate::findOrFail($id);
        if ($t->channel === 'email') {
            $t->fill($r->validate(['subject' => 'required|string|max:200', 'body' => 'required|string|max:4000']));
        } else {
            $d = $r->validate(['body' => 'required|string|max:1000', 'provider_template_id' => 'nullable|string|max:200', 'language' => ['sometimes', 'required', 'regex:/^[a-z]{2,3}(_[A-Z]{2})?$/']]);
            $t->fill($d + ['status' => empty($d['provider_template_id']) ? 'draft' : 'approved']);
        }
        Audit::save('template.updated', $t);

        return response()->json($t);
    }

    public function resetTemplate(string $id)
    {
        $t = NotificationTemplate::findOrFail($id);
        [$s, $b] = Templates::original($t->code, $t->channel) ?? throw Problem::notFound('Template');
        $t->fill(['subject' => $s, 'body' => $b]);
        Audit::save('template.reset', $t);

        return response()->json($t);
    }
}
