<?php

namespace App\Models;

use App\Support\TenantModel;

/** Debit and credit lines, append only. */
class LedgerEntry extends TenantModel
{
    protected $table = 'ledger_entries';

    public const UPDATED_AT = null;

    protected $casts = [
        'amount_minor' => 'integer',
        'created_at' => 'immutable_datetime',
    ];
}
