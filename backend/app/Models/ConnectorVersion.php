<?php

namespace App\Models;

use App\Support\GlobalModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Released versions of an adapter. */
class ConnectorVersion extends GlobalModel
{
    protected $table = 'connector_versions';

    protected $attributes = ['config_schema' => '{}'];

    protected $casts = [
        'config_schema' => 'array',
        'released_at' => 'immutable_datetime',
        'retired_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function connector(): BelongsTo
    {
        return $this->belongsTo(Connector::class, 'connector_id');
    }

    public function connectorCapabilities(): HasMany
    {
        return $this->hasMany(ConnectorCapability::class, 'connector_version_id');
    }
}
