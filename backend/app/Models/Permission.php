<?php

namespace App\Models;

use App\Support\GlobalModel;

/** Fixed list of permission codes. */
class Permission extends GlobalModel
{
    protected $table = 'permissions';

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
