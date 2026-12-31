<?php

namespace App\Models;

use App\Support\TenantModel;

/** One change of a prepaid wallet. Never edited; a mistake gets a second entry. */
class PrepaidEntry extends TenantModel
{
    protected $table = 'prepaid_entries';

    public const UPDATED_AT = null;

    protected $casts = ['amount_minor' => 'integer', 'balance_after_minor' => 'integer', 'created_at' => 'immutable_datetime'];
}
