<?php

namespace App\Models;

use App\Support\TenantModel;

/** Whether the buyer still wants a cash on delivery order. */
class CodConfirmation extends TenantModel
{
    protected $table = 'cod_confirmations';

    protected $attributes = ['status' => 'waiting', 'sent_count' => 0];

    protected $casts = ['amount_minor' => 'integer', 'sent_count' => 'integer', 'last_sent_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'answered_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
}
