<?php

namespace App\Models;

use App\Support\TenantModel;

/** An online payment into the prepaid wallet. */
class PrepaidRecharge extends TenantModel
{
    protected $table = 'prepaid_recharges';

    protected $attributes = ['status' => 'created'];

    protected $casts = ['amount_minor' => 'integer', 'checked_at' => 'immutable_datetime', 'paid_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
}
