<?php

namespace App\Models;

use App\Support\GlobalModel;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A person who signs in. One person may belong to several companies. */
class User extends GlobalModel implements AuthenticatableContract
{
    use Authenticatable;

    protected $table = 'users';

    protected $attributes = ['mfa_required' => false, 'status' => 'active', 'is_platform_admin' => false];

    protected $hidden = ['password_hash'];

    protected $casts = [
        'email_verified_at' => 'immutable_datetime',
        'last_login_at' => 'immutable_datetime',
        'mfa_required' => 'boolean',
        'is_platform_admin' => 'boolean',
    ];

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    public function getRememberTokenName(): string
    {
        return '';
    }

    public function userMfaMethods(): HasMany
    {
        return $this->hasMany(UserMfaMethod::class);
    }
}
