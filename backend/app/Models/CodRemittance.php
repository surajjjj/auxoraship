<?php

namespace App\Models;

use App\Support\TenantModel;

/** COD money paid by a courier. */
class CodRemittance extends TenantModel
{
    protected $table = 'cod_remittances';

    protected $casts = [
        'remitted_on' => 'immutable_date:Y-m-d',
        'gross_minor' => 'integer',
        'deductions_minor' => 'integer',
        'net_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function integrationAccount(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\IntegrationAccount::class, 'integration_account_id');
    }

    public function journal(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\LedgerJournal::class, 'journal_id');
    }

    public function billingDisputes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\BillingDispute::class, 'cod_remittance_id');
    }

    public function codRemittanceLines(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\CodRemittanceLine::class, 'cod_remittance_id');
    }
}
