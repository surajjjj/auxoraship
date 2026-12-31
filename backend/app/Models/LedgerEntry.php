<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Debit and credit lines, append only. */
class LedgerEntry extends TenantModel
{
    protected $table = 'ledger_entries';

    public const UPDATED_AT = null;

    protected $casts = [
        'amount_minor' => 'integer',
        'created_at' => 'immutable_datetime',
    ];

    public function journal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'journal_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'account_id');
    }
}
