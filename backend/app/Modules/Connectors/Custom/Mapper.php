<?php

namespace App\Modules\Connectors\Custom;

use Carbon\CarbonImmutable;

/**
 * The mapping language of the integration builder. It reads data by path and applies named changes. It never runs code.
 * A rule is {"path": "a.b.0.c", "default": x, "transform": ["trim", "minor", {"map": {"A": "b"}}, {"prefix": "x"}]} or {"value": x}.
 * A template is any JSON where "{{path}}" is replaced; a value that is only one placeholder keeps its type.
 */
final class Mapper
{
    public const TRANSFORMS = ['trim' => 'Remove spaces', 'upper' => 'Capital letters', 'lower' => 'Small letters', 'string' => 'As text', 'integer' => 'As whole number', 'number' => 'As number', 'minor' => 'Rupees to paise', 'rupees' => 'Paise to rupees', 'grams' => 'Kilograms to grams', 'date' => 'As date and time', 'digits' => 'Digits only', 'yes' => 'As yes or no'];

    public static function read(array $data, array $rules): array
    {
        $out = [];
        foreach ($rules as $field => $rule) {
            if (is_string($rule)) {
                $rule = ['path' => $rule];
            }
            $v = array_key_exists('value', $rule) ? $rule['value'] : data_get($data, $rule['path'] ?? '');
            if ($v === null || $v === '') {
                $v = $rule['default'] ?? null;
            }
            foreach ((array) ($rule['transform'] ?? []) as $k => $t) {
                $v = self::apply($v, is_string($k) ? [$k => $t] : $t);
            }
            data_set($out, $field, $v);
        }

        return $out;
    }

    private static function apply(mixed $v, string|array $t): mixed
    {
        if ($v === null) {
            return null;
        }
        if (is_array($t)) {
            $name = array_key_first($t);

            return match ($name) {
                'map' => $t['map'][(string) $v] ?? ($t['map']['*'] ?? $v),
                'prefix' => $t['prefix'].$v, 'suffix' => $v.$t['suffix'],
                'replace' => str_replace($t['replace'][0], $t['replace'][1], (string) $v),
                default => throw new \InvalidArgumentException("Unknown change: $name"),
            };
        }

        return match ($t) {
            'trim' => trim((string) $v), 'upper' => mb_strtoupper((string) $v), 'lower' => mb_strtolower((string) $v), 'string' => (string) $v, 'integer' => (int) $v, 'number' => (float) $v,
            'minor' => (int) round(((float) str_replace(',', '', (string) $v)) * 100), 'rupees' => round(((int) $v) / 100, 2), 'grams' => (int) round(((float) $v) * 1000),
            'date' => CarbonImmutable::parse(is_numeric($v) ? '@'.(strlen((string) (int) $v) > 11 ? intdiv((int) $v, 1000) : $v) : $v, 'Asia/Kolkata')->utc()->toIso8601ZuluString(),
            'digits' => preg_replace('/\D/', '', (string) $v), 'yes' => in_array(strtolower((string) $v), ['1', 'true', 'yes', 'y', 'success', 'ok'], true),
            default => throw new \InvalidArgumentException("Unknown change: $t"),
        };
    }

    public static function fill(mixed $template, array $data): mixed
    {
        if (is_array($template)) {
            // {"$each": "items", "do": {...}} repeats a template for each entry of a list.
            if (isset($template['$each'])) {
                return array_map(fn ($x) => self::fill($template['do'], ['item' => $x] + $data), array_values((array) data_get($data, $template['$each'], [])));
            }

            return array_map(fn ($x) => self::fill($x, $data), $template);
        }
        if (! is_string($template)) {
            return $template;
        }
        if (preg_match('/^\{\{\s*([\w.]+)(?:\s*\|\s*(\w+))?\s*\}\}$/', $template, $m)) {
            $v = data_get($data, $m[1]);

            return isset($m[2]) ? self::apply($v, $m[2]) : $v;
        }

        return preg_replace_callback('/\{\{\s*([\w.]+)(?:\s*\|\s*(\w+))?\s*\}\}/', function ($m) use ($data) {
            $v = data_get($data, $m[1]);
            $v = isset($m[2]) ? self::apply($v, $m[2]) : $v;

            return is_scalar($v) ? (string) $v : '';
        }, $template);
    }
}
