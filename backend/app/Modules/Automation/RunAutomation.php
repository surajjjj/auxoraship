<?php

namespace App\Modules\Automation;

use App\Models\AutomationRun;
use App\Support\TenantJob;

final class RunAutomation extends TenantJob
{
    public int $tries = 1;

    public function __construct(public string $runId)
    {
        $this->forTenant('automation');
    }

    protected function work(): void
    {
        $claimed = AutomationRun::where('id', $this->runId)->where(fn ($q) => $q->where('status', 'running')->orWhere(fn ($x) => $x->where('status', 'waiting')->where('resume_at', '<=', now())))->update(['status' => 'running', 'resume_at' => null]);
        if ($claimed) {
            Engine::run(AutomationRun::findOrFail($this->runId));
        }
    }
}
