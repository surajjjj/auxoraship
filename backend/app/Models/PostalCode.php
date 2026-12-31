<?php

namespace App\Models;

use App\Support\GlobalModel;

/** Pincode master. */
class PostalCode extends GlobalModel
{
    protected $table = 'postal_codes';

    protected $attributes = ['is_metro' => false, 'is_remote' => false];

    protected $casts = [
        'is_metro' => 'boolean',
        'is_remote' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
