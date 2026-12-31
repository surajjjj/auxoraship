<?php

namespace App\Models;

use App\Support\Bytea;
use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** CSV, Excel and SFTP imports. */
class ImportJob extends TenantModel
{
    protected $table = 'import_jobs';

    protected $attributes = ['status' => 'queued'];

    protected $casts = [
        'file_sha256' => Bytea::class,
        'total_rows' => 'integer',
        'failed_rows' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function importJobErrors(): HasMany
    {
        return $this->hasMany(ImportJobError::class, 'import_job_id');
    }
}
