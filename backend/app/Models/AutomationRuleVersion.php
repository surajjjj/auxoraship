<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public function automationRule(): BelongsTo
    {
        return $this->belongsTo(AutomationRule::class, 'automation_rule_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function automationRuns(): HasMany
    {
        return $this->hasMany(AutomationRun::class, 'automation_rule_version_id');
    }
}
