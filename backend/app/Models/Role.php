<?php

namespace App\Models;

use App\Support\TenantModel;

/** System and custom roles. */
class Role extends TenantModel
{
    protected $table = 'roles';

    protected $casts = [
        'is_system' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function rolePermissions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\RolePermission::class, 'role_id');
    }

    public function membershipRoles(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\MembershipRole::class, 'role_id');
    }
}
