<?php

namespace App\Models;

use App\Support\Bytea;
use App\Support\PgArray;
use App\Support\TenantModel;

/** An app that other companies can allow to use their data. */
class OauthApp extends TenantModel
{
    protected $table = 'oauth_apps';

    protected $hidden = ['tenant_id', 'secret_hash'];

    protected $attributes = ['status' => 'active', 'environment' => 'live'];

    protected $casts = ['redirect_uris' => PgArray::class, 'scopes' => PgArray::class, 'secret_hash' => Bytea::class, 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
}
