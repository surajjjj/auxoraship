<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A balanced money event, append only. */
class LedgerJournal extends TenantModel
{
    protected $table = 'ledger_journals';

    public const UPDATED_AT = null;

    protected $casts = [
        'occurred_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
    ];

    public function reversesJournal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'reverses_journal_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function ledgerJournalsByReversesJournal(): HasMany
    {
        return $this->hasMany(LedgerJournal::class, 'reverses_journal_id');
    }

    public function walletTransactionsByJournal(): HasMany
    {
        return $this->hasMany(WalletTransaction::class, 'journal_id');
    }

    public function shipmentChargesByJournal(): HasMany
    {
        return $this->hasMany(ShipmentCharge::class, 'journal_id');
    }

    public function codRemittancesByJournal(): HasMany
    {
        return $this->hasMany(CodRemittance::class, 'journal_id');
    }

    public function refundsByJournal(): HasMany
    {
        return $this->hasMany(Refund::class, 'journal_id');
    }
}
