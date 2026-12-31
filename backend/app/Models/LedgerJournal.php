<?php

namespace App\Models;

use App\Support\TenantModel;

/** A balanced money event, append only. */
class LedgerJournal extends TenantModel
{
    protected $table = 'ledger_journals';

    public const UPDATED_AT = null;

    protected $casts = [
        'occurred_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
    ];

    public function reversesJournal(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\LedgerJournal::class, 'reverses_journal_id');
    }

    public function createdBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }

    public function ledgerJournalsByReversesJournal(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\LedgerJournal::class, 'reverses_journal_id');
    }

    public function walletTransactionsByJournal(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\WalletTransaction::class, 'journal_id');
    }

    public function shipmentChargesByJournal(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ShipmentCharge::class, 'journal_id');
    }

    public function codRemittancesByJournal(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\CodRemittance::class, 'journal_id');
    }

    public function refundsByJournal(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Refund::class, 'journal_id');
    }
}
