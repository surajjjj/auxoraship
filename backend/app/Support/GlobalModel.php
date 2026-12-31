<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

abstract class GlobalModel extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['tenant_id'];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected function serializeDate(\DateTimeInterface $date): string
    {
        return CarbonImmutable::instance($date)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
