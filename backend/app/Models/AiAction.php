<?php

namespace App\Models;

use App\Support\TenantModel;

/** Suggested action and who allowed it. */
class AiAction extends TenantModel
{
    protected $table = 'ai_actions';

    protected $casts = [
        'decided_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function aiPrediction(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\AiPrediction::class, 'ai_prediction_id');
    }

    public function authorisedByUser(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'authorised_by_user');
    }

    public function authorisedByRule(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\AutomationRule::class, 'authorised_by_rule');
    }
}
