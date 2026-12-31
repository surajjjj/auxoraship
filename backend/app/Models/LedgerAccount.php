<?php

namespace App\Models;

use App\Support\TenantModel;

/** Chart of accounts. */
class LedgerAccount extends TenantModel
{
    protected $table = 'ledger_accounts';

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }

    public function wallets(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Wallet::class, 'ledger_account_id');
    }
}
