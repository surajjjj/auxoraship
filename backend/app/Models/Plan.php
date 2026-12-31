<?php

namespace App\Models;

use App\Support\GlobalModel;

/** Subscription plans that Auxoraship sells. */
class Plan extends GlobalModel
{
    protected $table = 'plans';

    protected $casts = [
        'monthly_price_minor' => 'integer',
        'limits' => 'array',
        'is_active' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
