<?php

namespace App\Models;

use App\Support\TenantModel;

/** Money a company has paid to Auxoraship in advance. */
class PrepaidWallet extends TenantModel
{
    protected $table = 'prepaid_wallets';

    protected $casts = ['balance_minor' => 'integer', 'low_balance_minor' => 'integer', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
}
