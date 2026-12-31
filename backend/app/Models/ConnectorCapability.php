<?php

namespace App\Models;

use App\Support\GlobalModel;

/** What the provider really supports, with evidence. */
class ConnectorCapability extends GlobalModel
{
    protected $table = 'connector_capabilities';

    protected $casts = [
        'verified_at' => 'immutable_date:Y-m-d',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function connectorVersion(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ConnectorVersion::class, 'connector_version_id');
    }
}
