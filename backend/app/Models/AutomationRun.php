<?php

namespace App\Models;

use App\Support\TenantModel;

/** One execution. */
class AutomationRun extends TenantModel
{
    protected $table = 'automation_runs';

    protected $casts = [
        'resume_at' => 'immutable_datetime',
        'finished_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function automationRuleVersion(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\AutomationRuleVersion::class, 'automation_rule_version_id');
    }

    public function triggerEvent(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\OutboxEvent::class, 'trigger_event_id');
    }

    public function automationRunSteps(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\AutomationRunStep::class, 'automation_run_id');
    }
}
