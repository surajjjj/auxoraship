<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class Sequence
{
    public static function next(string $code): int
    {
        return (int) DB::selectOne(
            'insert into number_sequences (tenant_id, code, last_value) values (?, ?, 1)
             on conflict (tenant_id, code) do update set last_value = number_sequences.last_value + 1 returning last_value',
            [Tenancy::require(), $code]
        )->last_value;
    }

    public static function number(string $prefix, int $pad = 6): string
    {
        return $prefix.'-'.str_pad((string) self::next($prefix), $pad, '0', STR_PAD_LEFT);
    }
}
