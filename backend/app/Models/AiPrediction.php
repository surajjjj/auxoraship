<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public function aiActions(): HasMany
    {
        return $this->hasMany(AiAction::class, 'ai_prediction_id');
    }
}
