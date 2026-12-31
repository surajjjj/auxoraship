<?php

namespace App\Modules\Shipments;

use App\Models\BookingAttempt;
use App\Support\TenantJob;

/** Runs once. A failure here is never repeated blindly, because the courier may already have the booking. */
final class BookShipment extends TenantJob
{
    public int $tries = 1;

    public function __construct(public string $attemptId)
    {
        $this->forTenant('booking');
    }

    protected function work(): void
    {
        BookingService::send(BookingAttempt::findOrFail($this->attemptId));
    }
}
