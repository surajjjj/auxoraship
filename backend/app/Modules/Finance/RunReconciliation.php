<?php

namespace App\Modules\Finance;

use App\Models\ReconciliationRun;
use App\Support\TenantJob;

final class RunReconciliation extends TenantJob
{
    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public string $runId)
    {
        $this->forTenant('sync');
    }

    protected function work(): void
    {
        Reconciler::run(ReconciliationRun::findOrFail($this->runId));
    }
}
