<?php

namespace App\Modules\Shipments;

use App\Models\Shipment;
use App\Support\TenantJob;

final class MakeLabel extends TenantJob
{
    public function __construct(public string $shipmentId)
    {
        $this->forTenant('default');
    }

    protected function work(): void
    {
        Documents::label(Shipment::findOrFail($this->shipmentId));
    }
}
