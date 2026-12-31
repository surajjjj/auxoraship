<?php

namespace App\Models;

use App\Support\TenantModel;

/** Money owed back to a buyer. */
class Refund extends TenantModel
{
    protected $table = 'refunds';

    protected $casts = [
        'amount_minor' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Order::class, 'order_id');
    }

    public function return(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ReturnRequest::class, 'return_id');
    }

    public function journal(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\LedgerJournal::class, 'journal_id');
    }
}
