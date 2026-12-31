<?php

namespace App\Models;

use App\Support\TenantModel;

/** Balance held with a provider. */
class Wallet extends TenantModel
{
    protected $table = 'wallets';

    protected $casts = [
        'provider_balance_minor' => 'integer',
        'provider_balance_at' => 'immutable_datetime',
        'low_balance_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }

    public function ledgerAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\LedgerAccount::class, 'ledger_account_id');
    }

    public function walletTransactions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\WalletTransaction::class, 'wallet_id');
    }
}
