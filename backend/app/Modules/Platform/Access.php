<?php

namespace App\Modules\Platform;

use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\Problem;
use Illuminate\Support\Facades\Auth;

final class Access
{
    public const SCOPES = [
        'orders:read' => 'See orders', 'orders:write' => 'Create, edit, hold and cancel orders',
        'inventory:read' => 'See products, stock and warehouses', 'inventory:write' => 'Change products, stock and warehouses',
        'rates:read' => 'Compare courier prices', 'rates:write' => 'Change rate cards and courier rules',
        'shipments:read' => 'See shipments and labels', 'shipments:write' => 'Book, cancel and hand over shipments',
        'tracking:read' => 'See tracking',
        'ndr:read' => 'See failed deliveries', 'ndr:write' => 'Act on failed deliveries',
        'returns:read' => 'See returns', 'returns:write' => 'Approve and inspect returns',
        'finance:read' => 'See COD, courier bills and the ledger', 'finance:write' => 'Import bills, raise disputes and record refunds',
        'integrations:read' => 'See connected stores and couriers', 'integrations:write' => 'Connect stores and couriers',
        'webhooks:read' => 'See webhooks', 'webhooks:write' => 'Change webhooks',
        'automation:read' => 'See automation rules', 'automation:write' => 'Change automation rules',
        'analytics:read' => 'See reports and AI scores',
        'admin:read' => 'See team, API keys and the audit log', 'admin:write' => 'Change team, API keys and settings',
    ];

    public const ROLES = [
        'owner' => ['Owner', ['*']],
        'admin' => ['Admin', ['*']],
        'operations' => ['Operations', ['orders:read', 'orders:write', 'inventory:read', 'rates:read', 'rates:write', 'shipments:read', 'shipments:write', 'tracking:read', 'ndr:read', 'ndr:write', 'returns:read', 'returns:write', 'integrations:read', 'automation:read', 'automation:write', 'analytics:read']],
        'warehouse' => ['Warehouse', ['orders:read', 'inventory:read', 'inventory:write', 'shipments:read', 'shipments:write', 'tracking:read', 'returns:read', 'returns:write']],
        'finance' => ['Finance', ['orders:read', 'shipments:read', 'tracking:read', 'rates:read', 'finance:read', 'finance:write', 'analytics:read']],
        'support' => ['Support', ['orders:read', 'shipments:read', 'tracking:read', 'ndr:read', 'ndr:write', 'returns:read', 'returns:write']],
        'viewer' => ['Viewer', ['orders:read', 'inventory:read', 'rates:read', 'shipments:read', 'tracking:read', 'ndr:read', 'returns:read', 'analytics:read']],
    ];

    /** @return array{scopes: list<string>, warehouses: ?array, roles: list<string>, must_enable_mfa: bool}|null */
    public static function forUser(string $userId): ?array
    {
        $m = Membership::where('user_id', $userId)->where('status', 'active')->first();
        if (! $m) {
            return null;
        }
        $roles = Role::whereIn('id', MembershipRole::where('membership_id', $m->id)->select('role_id'))->get();
        $codes = $roles->pluck('code')->all();
        $scopes = array_intersect(['owner', 'admin'], $codes) ? ['*'] : Permission::whereIn('id',
            RolePermission::whereIn('role_id', $roles->pluck('id'))->pluck('permission_id'))->pluck('code')->all();
        $user = User::with('userMfaMethods')->findOrFail($userId);

        return [
            'scopes' => $scopes, 'warehouses' => $m->warehouse_scope ?: null, 'roles' => $codes, 'membership_id' => $m->id,
            'must_enable_mfa' => $user->mfa_required && ! $user->userMfaMethods->contains(fn ($x) => $x->type === 'totp' && $x->confirmed_at),
        ];
    }

    /** The person who runs Auxoraship. What they save reaches every company, so for that a password alone is not enough. */
    public static function staff(bool $write = false): User
    {
        $u = Auth::user() ?? throw new Problem(401, 'unauthenticated', 'Sign in first.');
        if (! $u->is_platform_admin) {
            throw new Problem(403, 'missing_permission', 'Only Auxoraship staff can see this.');
        }
        if ($write && ! $u->userMfaMethods()->where('type', 'totp')->whereNotNull('confirmed_at')->exists()) {
            throw new Problem(403, 'mfa_required', 'Turn on two-step sign-in to continue.');
        }

        return $u;
    }

    public static function seedRoles(): void
    {
        $ids = Permission::pluck('id', 'code');
        foreach (self::ROLES as $code => [$name, $scopes]) {
            $role = Role::firstOrCreate(['code' => $code], ['name' => $name, 'is_system' => true]);
            foreach ($scopes === ['*'] ? array_keys(self::SCOPES) : $scopes as $s) {
                RolePermission::firstOrCreate(['role_id' => $role->id, 'permission_id' => $ids[$s]]);
            }
        }
    }
}
