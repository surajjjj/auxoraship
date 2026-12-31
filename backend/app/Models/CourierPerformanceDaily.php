<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Delivery, RTO and delay facts per lane. */
class CourierPerformanceDaily extends TenantModel
{
    protected $table = 'courier_performance_daily';

    protected $attributes = ['shipped' => 0, 'delivered' => 0, 'rto' => 0, 'ndr' => 0, 'delayed' => 0, 'total_transit_hours' => 0];

    protected $casts = [
        'stat_date' => 'immutable_date:Y-m-d',
        'shipped' => 'integer',
        'delivered' => 'integer',
        'rto' => 'integer',
        'ndr' => 'integer',
        'delayed' => 'integer',
        'total_transit_hours' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function courierService(): BelongsTo
    {
        return $this->belongsTo(CourierService::class, 'courier_service_id');
    }
}
