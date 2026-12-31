<?php

namespace App\Models;

use App\Support\GlobalModel;

/** Pincode master. */
class PostalCode extends GlobalModel
{
    protected $table = 'postal_codes';

    protected $casts = [
        'is_metro' => 'boolean',
        'is_remote' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
