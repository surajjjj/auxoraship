<?php

namespace App\Models;

use App\Support\TenantModel;

/** Links a user to a tenant. */
class Membership extends TenantModel
{
    protected $table = 'memberships';

    protected $casts = [
        'joined_at' => 'immutable_datetime',
        'warehouse_scope' => \App\Support\PgArray::class,
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'user_id');
    }

    public function invitedBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'invited_by');
    }

    public function membershipRoles(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\MembershipRole::class, 'membership_id');
    }
}
