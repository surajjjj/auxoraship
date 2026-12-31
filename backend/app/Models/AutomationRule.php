<?php

namespace App\Models;

use App\Support\TenantModel;

/** A rule and its current version. */
class AutomationRule extends TenantModel
{
    protected $table = 'automation_rules';

    protected $casts = [
        'priority' => 'integer',
        'current_version' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function automationRuleVersions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\AutomationRuleVersion::class, 'automation_rule_id');
    }

    public function aiActionsByAuthorisedByR(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\AiAction::class, 'authorised_by_rule');
    }
}
