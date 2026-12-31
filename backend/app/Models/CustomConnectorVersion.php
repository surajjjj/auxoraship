<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public function customConnector(): BelongsTo
    {
        return $this->belongsTo(CustomConnector::class, 'custom_connector_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function customConnectorTests(): HasMany
    {
        return $this->hasMany(CustomConnectorTest::class, 'custom_connector_version_id');
    }

    public function integrationAccounts(): HasMany
    {
        return $this->hasMany(IntegrationAccount::class, 'custom_connector_version_id');
    }
}
