<?php

namespace App\Models;

use App\Support\GlobalModel;

/** Raw provider status to Auxoraship status. */
class ConnectorStatusMap extends GlobalModel
{
    protected $table = 'connector_status_maps';

    protected $casts = [
        'is_ndr' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function connector(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Connector::class, 'connector_id');
    }
}
