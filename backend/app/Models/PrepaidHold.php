<?php

namespace App\Models;

use App\Support\TenantModel;

/** Money kept aside until the courier answers a booking. */
class PrepaidHold extends TenantModel
{
    protected $table = 'prepaid_holds';

    protected $attributes = ['status' => 'open'];

    protected $casts = ['amount_minor' => 'integer', 'price' => 'array', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
}
