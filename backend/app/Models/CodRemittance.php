<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** COD money paid by a courier. */
class CodRemittance extends TenantModel
{
    protected $table = 'cod_remittances';

    protected $attributes = ['deductions_minor' => 0, 'status' => 'imported'];

    protected $casts = [
        'remitted_on' => 'immutable_date:Y-m-d',
        'gross_minor' => 'integer',
        'deductions_minor' => 'integer',
        'net_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): BelongsTo
    {
        return $this->belongsTo(IntegrationAccount::class, 'integration_account_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(LedgerJournal::class, 'journal_id');
    }

    public function billingDisputes(): HasMany
    {
        return $this->hasMany(BillingDispute::class, 'cod_remittance_id');
    }

    public function codRemittanceLines(): HasMany
    {
        return $this->hasMany(CodRemittanceLine::class, 'cod_remittance_id');
    }
}
