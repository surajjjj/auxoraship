<?php

namespace App\Models;

use App\Support\Bytea;
use App\Support\PgArray;
use App\Support\TenantModel;

/** This company allowed an app. Codes and refresh tokens are stored as hashes. */
class OauthGrant extends TenantModel
{
    protected $table = 'oauth_grants';

    protected $casts = ['scopes' => PgArray::class, 'code_hash' => Bytea::class, 'refresh_hash' => Bytea::class, 'previous_refresh_hash' => Bytea::class, 'code_expires_at' => 'immutable_datetime', 'refresh_expires_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
}
