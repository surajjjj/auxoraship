<?php

namespace App\Models;

use App\Support\TenantModel;

/** CSV, Excel and SFTP imports. */
class ImportJob extends TenantModel
{
    protected $table = 'import_jobs';

    protected $casts = [
        'file_sha256' => \App\Support\Bytea::class,
        'total_rows' => 'integer',
        'failed_rows' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function createdBy(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }

    public function importJobErrors(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ImportJobError::class, 'import_job_id');
    }
}
