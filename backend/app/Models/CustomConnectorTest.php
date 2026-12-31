<?php

namespace App\Models;

use App\Support\TenantModel;

/** Connection and sample payload test runs. */
class CustomConnectorTest extends TenantModel
{
    protected $table = 'custom_connector_tests';

    protected $casts = [
        'request_redacted' => 'array',
        'response_redacted' => 'array',
        'succeeded' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function customConnectorVersion(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\CustomConnectorVersion::class, 'custom_connector_version_id');
    }
}
