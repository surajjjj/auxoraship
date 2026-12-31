<?php

namespace App\Models;

use App\Support\TenantModel;

/** Each condition, delay or action. */
class AutomationRunStep extends TenantModel
{
    protected $table = 'automation_run_steps';

    protected $casts = [
        'attempts' => 'integer',
        'input' => 'array',
        'output' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function automationRun(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\AutomationRun::class, 'automation_run_id');
    }
}
