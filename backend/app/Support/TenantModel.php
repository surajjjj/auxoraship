<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/** A row that belongs to one tenant. The scope below is a second lock; row-level security is the first. */
abstract class TenantModel extends GlobalModel
{
    protected static function booted(): void
    {
        static::addGlobalScope('tenant', function (Builder $q) {
            $q->where($q->getModel()->getTable().'.tenant_id', Tenancy::require());
        });
        static::creating(function (self $m) {
            $m->tenant_id = Tenancy::require();
        });
    }
}
