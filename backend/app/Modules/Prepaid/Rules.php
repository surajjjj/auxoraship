<?php

namespace App\Modules\Prepaid;

use App\Modules\Connectors\Vault;
use App\Support\Problem;
use Illuminate\Support\Facades\DB;

/**
 * What a company pays from its prepaid wallet. The super admin decides every rule.
 * No rule has a default: until all are answered the wallet cannot be switched on.
 */
final class Rules
{
    public const FIELDS = ['basis', 'margin_bp', 'margin_fixed_minor', 'gst_bp', 'rto', 'cancel', 'min_recharge_minor'];

    private const NAMES = ['basis' => 'what a shipment costs', 'margin_bp' => 'your margin in percent', 'margin_fixed_minor' => 'your amount for each shipment', 'gst_bp' => 'GST on your own part',
        'rto' => 'what happens on RTO', 'cancel' => 'what happens on a cancellation', 'min_recharge_minor' => 'the smallest recharge'];

    /** @return array{enabled: bool, basis: ?string, margin_bp: ?int, margin_fixed_minor: ?int, gst_bp: ?int, rto: ?string, cancel: ?string, min_recharge_minor: ?int} */
    public static function get(): array
    {
        $x = DB::table('platform_settings')->where('code', 'wallet')->value('sealed');

        return ($x ? (array) json_decode(Vault::openForPlatform('setting|wallet', $x), true) : []) + ['enabled' => false] + array_fill_keys(self::FIELDS, null);
    }

    public static function on(): bool
    {
        return self::get()['enabled'];
    }

    /** @return list<string> */
    public static function missing(array $r): array
    {
        $need = $r['basis'] === 'fee_only' ? ['basis', 'margin_fixed_minor', 'cancel', 'min_recharge_minor'] : ['basis', 'margin_bp', 'margin_fixed_minor', 'rto', 'cancel', 'min_recharge_minor'];
        if (($r['margin_bp'] ?? 0) > 0 || ($r['margin_fixed_minor'] ?? 0) > 0) {
            $need[] = 'gst_bp';
        }

        return array_values(array_map(fn ($k) => self::NAMES[$k], array_filter($need, fn ($k) => $r[$k] === null)));
    }

    public static function save(array $d, string $by): void
    {
        $r = array_replace(self::get(), $d);
        if ($r['enabled'] && $left = self::missing($r)) {
            throw Problem::conflict('rules_missing', 'First decide '.implode(', ', $left).'.');
        }
        self::write($r, $by);
    }

    private static function write(array $r, ?string $by): void
    {
        DB::table('platform_settings')->updateOrInsert(['code' => 'wallet'], ['sealed' => Vault::sealForPlatform('setting|wallet', json_encode($r))] + ($by ? ['updated_by' => $by] : []));
    }

    public static function rewrap(): int
    {
        return DB::table('platform_settings')->where('code', 'wallet')->exists() ? (self::write(self::get(), null) ?? 1) : 0;
    }

    /**
     * The price of one shipment, with every part, so that it can be explained later.
     *
     * @return array{courier_minor: int, margin_minor: int, gst_minor: int, total_minor: int}
     */
    public static function price(array $r, int $courierTotal, bool $margin = true): array
    {
        $courier = $r['basis'] === 'fee_only' ? 0 : $courierTotal;
        $own = $margin ? self::part($courier, $r['basis'] === 'fee_only' ? 0 : (int) $r['margin_bp']) + (int) $r['margin_fixed_minor'] : 0;
        $gst = self::part($own, (int) $r['gst_bp']);

        return ['courier_minor' => $courier, 'margin_minor' => $own, 'gst_minor' => $gst, 'total_minor' => $courier + $own + $gst];
    }

    /** Whole paise, half a paisa goes up. */
    private static function part(int $amount, int $bp): int
    {
        return intdiv($amount * $bp + 5000, 10000);
    }
}
