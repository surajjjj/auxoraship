<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lines as the provider reports them. */
class WalletTransaction extends TenantModel
{
    protected $table = 'wallet_transactions';

    public const UPDATED_AT = null;

    protected $casts = [
        'amount_minor' => 'integer',
        'balance_after_minor' => 'integer',
        'occurred_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
    ];

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'wallet_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'journal_id');
    }
}
