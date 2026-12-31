<?php

namespace App\Modules\Platform;

use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\SalesChannel;
use App\Models\User;
use App\Modules\Finance\Ledger;
use App\Modules\Notifications\Templates;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TenantSetup
{
    public function create(string $name, User $owner): string
    {
        $slug = Str::limit(Str::slug($name) ?: 'company', 40, '').'-'.strtolower(Str::random(5));
        $id = DB::selectOne('select register_tenant(?, ?) as id', [$name, $slug])->id;
        Tenancy::run($id, function () use ($owner) {
            DB::transaction(function () use ($owner) {
                Access::seedRoles();
                $m = Membership::create(['user_id' => $owner->id, 'status' => 'active', 'joined_at' => now()]);
                MembershipRole::create(['membership_id' => $m->id, 'role_id' => Role::where('code', 'owner')->firstOrFail()->id]);
                SalesChannel::create(['name' => 'Manual orders', 'type' => 'manual']);
                SalesChannel::create(['name' => 'API', 'type' => 'api']);
                SalesChannel::create(['name' => 'File import', 'type' => 'file']);
                Ledger::seedAccounts();
                Templates::seed();
            });
        });

        return $id;
    }
}
