<?php

namespace App\Support;

use App\Models\Tenant;

/** Tenant settings with safe defaults. */
final class Settings
{
    public const DEFAULTS = [
        'score_weights' => ['cost' => 40, 'speed' => 20, 'success' => 25, 'rto' => 15],
        'weight_tolerance_g' => 50,
        'default_package' => ['weight_g' => 500, 'length_mm' => 200, 'width_mm' => 150, 'height_mm' => 100],
        'label_size' => 'A6',
        'invoice_prefix' => 'INV',
        'low_stock_at' => 5,
        'ndr_respond_hours' => 24,
        'hold_risky_cod' => false,
        'risky_cod_score' => 0.7,
        // mode: off, risky or all. no_answer: hold or cancel.
        'cod_confirm' => ['mode' => 'off', 'min_minor' => 0, 'hours' => 24, 'no_answer' => 'hold'],
        'sync_to_channel' => true,
        'notify_buyer' => ['out_for_delivery' => false, 'delivered' => false, 'ndr' => false, 'cod_confirm' => true],
        'notify_sms' => ['out_for_delivery' => false, 'delivered' => false, 'ndr' => false, 'cod_confirm' => true],
        'notify_whatsapp' => ['out_for_delivery' => false, 'delivered' => false, 'ndr' => false, 'cod_confirm' => true],
        'export' => ['iec' => null, 'terms' => 'DAP', 'lut' => null],
        'brand' => ['support_email' => null, 'support_phone' => null],
        'cod_remit_days' => 8,
    ];

    private static array $cache = [];

    public static function all(): array
    {
        $id = Tenancy::require();

        return self::$cache[$id] ??= array_replace_recursive(self::DEFAULTS, Tenant::findOrFail($id)->settings ?? []);
    }

    public static function get(string $key): mixed
    {
        return data_get(self::all(), $key);
    }

    public static function timezone(): string
    {
        return Tenancy::id() ? (self::$cache['tz:'.Tenancy::id()] ??= Tenant::find(Tenancy::id())?->timezone ?? 'Asia/Kolkata') : 'Asia/Kolkata';
    }

    public static function forget(): void
    {
        self::$cache = [];
    }
}
