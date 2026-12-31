<?php

namespace App\Models;

use App\Support\TenantModel;

/** Immutable copy of the rule graph. */
class AutomationRuleVersion extends TenantModel
{
    protected $table = 'automation_rule_versions';

    protected $casts = [
        'version' => 'integer',
        'definition' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function automationRule(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\AutomationRule::class, 'automation_rule_id');
    }

    public function createdBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }

    public function automationRuns(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\AutomationRun::class, 'automation_rule_version_id');
    }
}
