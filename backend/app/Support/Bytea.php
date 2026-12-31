<?php

namespace App\Support;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

final class Bytea implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_resource($value)) {
            rewind($value);
            $value = stream_get_contents($value);
        }

        return str_starts_with($value, '\\x') ? hex2bin(substr($value, 2)) : $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : '\\x'.bin2hex($value);
    }
}
