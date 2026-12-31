<?php

namespace App\Modules\Intelligence;

use App\Models\ReportExport;
use App\Support\Tenancy;
use App\Support\TenantJob;

final class MakeReport extends TenantJob
{
    public int $tries = 2;

    public int $timeout = 1800;

    public function __construct(public string $exportId)
    {
        $this->forTenant('sync');
    }

    protected function work(): void
    {
        Reports::export(ReportExport::findOrFail($this->exportId));
    }

    public function failed(\Throwable $e): void
    {
        Tenancy::run($this->tenantId, fn () => ReportExport::where('id', $this->exportId)->update(['status' => 'failed']));
    }
}
