<?php

namespace App\Models;

use App\Support\TenantModel;

/** Score, model version and reasons. */
class AiPrediction extends TenantModel
{
    protected $table = 'ai_predictions';

    public const UPDATED_AT = null;

    protected $casts = [
        'score' => 'float',
        'reasons' => 'array',
        'feature_snapshot' => 'array',
        'created_at' => 'immutable_datetime',
    ];

    public function aiActions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\AiAction::class, 'ai_prediction_id');
    }
}
