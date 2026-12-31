<?php

namespace App\Modules\Orders;

use App\Models\IntegrationAccount;
use App\Support\TenantJob;
use Illuminate\Contracts\Queue\ShouldBeUnique;

final class PullOrders extends TenantJob implements ShouldBeUnique
{
    public int $timeout = 600;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(public string $accountId, public string $mode = 'poll', public ?string $since = null)
    {
        $this->forTenant('sync');
    }

    public function uniqueId(): string
    {
        return $this->accountId.$this->mode;
    }

    protected function work(): void
    {
        $a = IntegrationAccount::findOrFail($this->accountId);
        if (in_array($a->status, ['active', 'error'], true)) {
            ChannelSync::pull($a, $this->mode, $this->since);
        }
    }
}
