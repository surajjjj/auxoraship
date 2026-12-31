<?php

namespace App\Models;

use App\Support\TenantModel;

/** Connectors made in the integration builder. */
class CustomConnector extends TenantModel
{
    protected $table = 'custom_connectors';

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function customConnectorVersions(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\CustomConnectorVersion::class, 'custom_connector_id');
    }
}
