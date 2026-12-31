<?php

namespace App\Models;

use App\Support\GlobalModel;

/** Released versions of an adapter. */
class ConnectorVersion extends GlobalModel
{
    protected $table = 'connector_versions';

    protected $casts = [
        'config_schema' => 'array',
        'released_at' => 'immutable_datetime',
        'retired_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function connector(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Connector::class, 'connector_id');
    }
}
