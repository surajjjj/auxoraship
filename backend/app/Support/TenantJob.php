<?php

namespace App\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** A queued job that always runs inside the tenant that created it. */
abstract class TenantJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public string $tenantId;

    public int $tries = 5;

    public int $timeout = 120;

    protected function forTenant(string $queue = 'default'): void
    {
        $this->tenantId = Tenancy::require();
        $this->onQueue($queue);
        $this->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60, 300, 1800];
    }

    final public function handle(): void
    {
        $before = Actor::current();
        Actor::become(new Actor);
        try {
            Tenancy::run($this->tenantId, fn () => $this->work());
        } finally {
            Actor::become($before);
        }
    }

    abstract protected function work(): void;
}
