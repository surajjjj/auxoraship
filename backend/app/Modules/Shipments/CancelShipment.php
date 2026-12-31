<?php

namespace App\Modules\Shipments;

use App\Models\Shipment;
use App\Support\TenantJob;

final class CancelShipment extends TenantJob
{
    public int $tries = 1;

    public function __construct(public string $shipmentId, public string $was)
    {
        $this->forTenant('booking');
    }

    protected function work(): void
    {
        BookingService::cancelNow(Shipment::findOrFail($this->shipmentId), $this->was);
    }
}
