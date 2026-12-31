<?php

namespace App\Modules\Shipments;

use App\Models\BookingAttempt;
use App\Support\TenantJob;

final class ResolveBooking extends TenantJob
{
    private const WAIT = [120, 300, 900, 1800, 7200];

    public int $tries = 1;

    public function __construct(public string $attemptId, public int $round = 0)
    {
        $this->forTenant('booking');
    }

    protected function work(): void
    {
        $a = BookingAttempt::findOrFail($this->attemptId);
        if ($a->status !== 'unknown') {
            return;
        }
        $r = BookingService::resolve($a);
        if ($r->status !== 'unavailable' && $a->refresh()->status === 'unknown' && isset(self::WAIT[$this->round]) && config('queue.default') !== 'sync') {
            self::dispatch($this->attemptId, $this->round + 1)->delay(self::WAIT[$this->round]);
        }
    }
}
