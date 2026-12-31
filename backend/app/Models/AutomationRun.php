<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public function automationRuleVersion(): BelongsTo
    {
        return $this->belongsTo(AutomationRuleVersion::class, 'automation_rule_version_id');
    }

    public function triggerEvent(): BelongsTo
    {
        return $this->belongsTo(OutboxEvent::class, 'trigger_event_id');
    }

    public function automationRunSteps(): HasMany
    {
        return $this->hasMany(AutomationRunStep::class, 'automation_run_id');
    }
}
