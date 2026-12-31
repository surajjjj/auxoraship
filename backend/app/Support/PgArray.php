<?php

namespace App\Support;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/** PostgreSQL text[] and uuid[] columns as PHP lists. */
final class PgArray implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        return $value === null ? null : self::parse($value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : self::format($value);
    }

    public static function format(array $list): string
    {
        return '{'.implode(',', array_map(
            fn ($v) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v).'"', array_values($list)
        )).'}';
    }

    /** @return list<string> */
    public static function parse(string $text): array
    {
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|([^{},]+)/', $text, $m, PREG_SET_ORDER);

        return array_map(fn ($x) => ($x[2] ?? '') !== '' ? $x[2] : preg_replace('/\\\\(.)/', '$1', $x[1]), $m);
    }
}
