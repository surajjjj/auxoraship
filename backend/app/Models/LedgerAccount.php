<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Chart of accounts. */
class LedgerAccount extends TenantModel
{
    protected $table = 'ledger_accounts';

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }

    public function wallets(): HasMany
    {
        return $this->hasMany(Wallet::class, 'ledger_account_id');
    }
}
