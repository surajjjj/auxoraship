<?php

namespace App\Modules\Connectors\Couriers;

use App\Modules\Connectors\Channels\IndianStates;
use App\Modules\Connectors\Result;

/** What the international couriers share: address lines of a fixed length, state letters, weights and price answers. */
trait Abroad
{
    /** Splits the address between words. Returns null when it does not fit, because a cut address loses parcels. */
    private static function lines(array $a, int $width, int $count = 3): ?array
    {
        $text = preg_replace('/\s+/', ' ', self::line($a));
        $lines = explode("\n", wordwrap($text, $width, "\n", false));

        return count($lines) <= $count && max(array_map('mb_strlen', $lines)) <= $width ? $lines : null;
    }

    private static function region(array $a): ?string
    {
        return $a['country'] === 'IN' ? IndianStates::iso($a['state']) : (preg_match('/^[A-Za-z]{2,3}$/', trim((string) $a['state'])) ? strtoupper(trim($a['state'])) : null);
    }

    private static function digits(?string $phone): string
    {
        return preg_replace('/\D/', '', (string) $phone);
    }

    private static function kg(array $s): float
    {
        return round(self::weight($s) / 1000, 3);
    }

    /** Net weight of each line in kg. Lines without their own weight share what is left of the parcel. */
    private static function lineWeights(array $s): array
    {
        $known = array_sum(array_map(fn ($i) => ($i['weight_g'] ?? 0) * $i['quantity'], $s['items']));
        $open = array_sum(array_map(fn ($i) => empty($i['weight_g']) ? $i['quantity'] : 0, $s['items']));
        $total = self::weight($s);
        if ($known > $total || ($open && $known >= $total)) {
            $pieces = array_sum(array_column($s['items'], 'quantity'));

            return array_map(fn ($i) => max(0.001, round($total * $i['quantity'] / $pieces / 1000, 3)), $s['items']);
        }

        return array_map(fn ($i) => max(0.001, round((empty($i['weight_g']) ? ($total - $known) * $i['quantity'] / $open : $i['weight_g'] * $i['quantity']) / 1000, 3)), $s['items']);
    }

    private static function blocked(array $s): ?Result
    {
        return match (true) {
            empty($s['customs']) => Result::refused('abroad_only', 'This account sends parcels only to other countries.'),
            count($s['packages']) > 1 => Result::refused('single_box_only', 'Several boxes in one shipment are not built for this courier. Make one shipment for each box.'),
            $s['payment_method'] === 'cod' => Result::refused('no_cod', 'Cash on delivery is not possible to another country.'),
            default => null,
        };
    }

    private static function tooLong(string $courier, int $width): Result
    {
        return Result::refused('address_too_long', "$courier takes three address lines of $width characters. Shorten the address on the order.");
    }

    /** A price can be compared only in rupees. */
    private static function quote(string $code, mixed $total, ?string $currency, mixed $tax = 0, ?int $days = null): array
    {
        if (! is_numeric($total) || (float) $total <= 0) {
            return ['service_code' => $code, 'status' => 'error', 'error' => 'The courier sent no price.'];
        }
        if ($currency !== 'INR') {
            return ['service_code' => $code, 'status' => 'error', 'error' => "The courier priced this in $currency. Add your contract as a rate card in rupees."];
        }
        $t = self::minor($total);
        $x = min($t, self::minor($tax ?? 0));

        return ['service_code' => $code, 'status' => 'quoted', 'freight_minor' => $t - $x, 'cod_minor' => 0, 'surcharge_minor' => 0, 'tax_minor' => $x, 'total_minor' => $t, 'eta_days' => $days];
    }
}
