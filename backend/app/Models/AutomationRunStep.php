<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Each condition, delay or action. */
class AutomationRunStep extends TenantModel
{
    protected $table = 'automation_run_steps';

    protected $attributes = ['attempts' => 1];

    protected $casts = [
        'attempts' => 'integer',
        'input' => 'array',
        'output' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function automationRun(): BelongsTo
    {
        return $this->belongsTo(AutomationRun::class, 'automation_run_id');
    }
}
