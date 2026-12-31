<?php

namespace App\Models;

use App\Support\GlobalModel;

/** A seller company, the unit of isolation. */
class Tenant extends GlobalModel
{
    protected $table = 'tenants';

    protected $casts = [
        'settings' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
