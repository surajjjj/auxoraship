<?php

namespace App\Modules\Files;

use App\Models\ImportJob;
use App\Support\TenantJob;

final class RunImport extends TenantJob
{
    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public string $jobId, public array $mapping, public array $options)
    {
        $this->forTenant('sync');
    }

    protected function work(): void
    {
        $j = ImportJob::findOrFail($this->jobId);
        if ($j->status === 'queued') {
            $j->update(['status' => 'validating']);
            Importer::run($j, $this->mapping, $this->options);
        }
    }
}
