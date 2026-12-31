<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Connectors made in the integration builder. */
class CustomConnector extends TenantModel
{
    protected $table = 'custom_connectors';

    protected $attributes = ['status' => 'draft'];

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function customConnectorVersions(): HasMany
    {
        return $this->hasMany(CustomConnectorVersion::class, 'custom_connector_id');
    }
}
