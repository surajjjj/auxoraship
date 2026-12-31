<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Suggested action and who allowed it. */
class AiAction extends TenantModel
{
    protected $table = 'ai_actions';

    protected $attributes = ['status' => 'suggested'];

    protected $casts = [
        'decided_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function aiPrediction(): BelongsTo
    {
        return $this->belongsTo(AiPrediction::class, 'ai_prediction_id');
    }

    public function authorisedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorised_by_user');
    }

    public function authorisedByRule(): BelongsTo
    {
        return $this->belongsTo(AutomationRule::class, 'authorised_by_rule');
    }
}
