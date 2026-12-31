<?php

namespace App\Models;

use App\Support\TenantModel;

/** Request counts for usage analytics. */
class ApiUsageDaily extends TenantModel
{
    protected $table = 'api_usage_daily';

    protected $casts = [
        'usage_date' => 'immutable_date:Y-m-d',
        'request_count' => 'integer',
        'error_count' => 'integer',
        'p95_ms' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function apiClient(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ApiClient::class, 'api_client_id');
    }
}
