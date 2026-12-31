<?php

namespace App\Models;

use App\Support\TenantModel;

/** Running document numbers. */
class NumberSequence extends TenantModel
{
    protected $table = 'number_sequences';

    protected $casts = [
        'last_value' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
