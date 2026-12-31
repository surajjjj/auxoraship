<?php

namespace App\Models;

use App\Support\TenantModel;

/** Delivery, RTO and delay facts per lane. */
class CourierPerformanceDaily extends TenantModel
{
    protected $table = 'courier_performance_daily';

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

    public function courierService(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\CourierService::class, 'courier_service_id');
    }
}
