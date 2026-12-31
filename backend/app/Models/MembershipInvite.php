<?php

namespace App\Models;

use App\Support\TenantModel;

/** Invitations to join a company. */
class MembershipInvite extends TenantModel
{
    protected $table = 'membership_invites';

    protected $casts = [
        'expires_at' => 'immutable_datetime',
        'accepted_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
