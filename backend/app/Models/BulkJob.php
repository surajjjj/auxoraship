<?php

namespace App\Models;

use App\Support\TenantModel;

/** Progress of a bulk action. */
class BulkJob extends TenantModel
{
    protected $table = 'bulk_jobs';

    protected $attributes = ['status' => 'queued', 'total' => 0, 'succeeded' => 0, 'failed' => 0, 'results' => '[]'];

    protected $casts = [
        'total' => 'integer',
        'results' => 'array',
        'finished_at' => 'immutable_datetime',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
