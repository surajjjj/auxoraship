<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A rule and its current version. */
class AutomationRule extends TenantModel
{
    protected $table = 'automation_rules';

    protected $attributes = ['priority' => 100, 'status' => 'draft', 'current_version' => 1];

    protected $casts = [
        'priority' => 'integer',
        'current_version' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function automationRuleVersions(): HasMany
    {
        return $this->hasMany(AutomationRuleVersion::class, 'automation_rule_id');
    }

    public function aiActionsByAuthorisedByR(): HasMany
    {
        return $this->hasMany(AiAction::class, 'authorised_by_rule');
    }
}
