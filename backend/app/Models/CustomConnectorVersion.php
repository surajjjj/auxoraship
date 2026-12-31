<?php

namespace App\Models;

use App\Support\TenantModel;

/** Immutable definition of each version. */
class CustomConnectorVersion extends TenantModel
{
    protected $table = 'custom_connector_versions';

    protected $casts = [
        'version' => 'integer',
        'definition' => 'array',
        'published_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function customConnector(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\CustomConnector::class, 'custom_connector_id');
    }

    public function createdBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }

    public function customConnectorTests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\CustomConnectorTest::class, 'custom_connector_version_id');
    }

    public function integrationAccounts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\IntegrationAccount::class, 'custom_connector_version_id');
    }
}
