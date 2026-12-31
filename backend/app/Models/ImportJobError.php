<?php

namespace App\Models;

use App\Support\TenantModel;

/** Row errors from an import. */
class ImportJobError extends TenantModel
{
    protected $table = 'import_job_errors';

    protected $casts = [
        'row_number' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function importJob(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ImportJob::class, 'import_job_id');
    }
}
