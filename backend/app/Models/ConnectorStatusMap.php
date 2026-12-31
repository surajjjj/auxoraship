<?php

namespace App\Models;

use App\Support\GlobalModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Raw provider status to Auxoraship status. */
class ConnectorStatusMap extends GlobalModel
{
    protected $table = 'connector_status_maps';

    protected $attributes = ['is_ndr' => false];

    protected $casts = [
        'is_ndr' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function connector(): BelongsTo
    {
        return $this->belongsTo(Connector::class, 'connector_id');
    }
}
