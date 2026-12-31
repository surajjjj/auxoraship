<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Request counts for usage analytics. */
class ApiUsageDaily extends TenantModel
{
    protected $table = 'api_usage_daily';

    protected $attributes = ['request_count' => 0, 'error_count' => 0];

    protected $casts = [
        'usage_date' => 'immutable_date:Y-m-d',
        'request_count' => 'integer',
        'error_count' => 'integer',
        'p95_ms' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function apiClient(): BelongsTo
    {
        return $this->belongsTo(ApiClient::class, 'api_client_id');
    }
}
