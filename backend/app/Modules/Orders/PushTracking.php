<?php

namespace App\Modules\Orders;

use App\Models\Shipment;
use App\Support\TenantJob;

final class PushTracking extends TenantJob
{
    public function __construct(public string $shipmentId)
    {
        $this->forTenant('sync');
    }

    protected function work(): void
    {
        $r = ChannelSync::pushTracking(Shipment::findOrFail($this->shipmentId));
        if ($r->status === 'unknown' || in_array($r->code, ['not_sent', 'provider_rate_limit'], true)) {
            throw new \RuntimeException('The store did not take the tracking number: '.$r->message);
        }
    }
}
