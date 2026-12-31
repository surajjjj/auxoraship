<?php

namespace App\Models;

use App\Support\GlobalModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What the provider really supports, with evidence. */
class ConnectorCapability extends GlobalModel
{
    protected $table = 'connector_capabilities';

    protected $casts = [
        'verified_at' => 'immutable_date:Y-m-d',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function connectorVersion(): BelongsTo
    {
        return $this->belongsTo(ConnectorVersion::class, 'connector_version_id');
    }
}
