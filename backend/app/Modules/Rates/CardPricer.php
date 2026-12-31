<?php

namespace App\Modules\Rates;

use App\Models\RateCard;
use App\Models\RateCardSlab;
use App\Models\RateCardSurcharge;

/** Works out a price from the contract that the seller typed in. */
final class CardPricer
{
    public static function active(string $serviceId, ?\DateTimeInterface $on = null): ?RateCard
    {
        $d = ($on ?? now('Asia/Kolkata'))->format('Y-m-d');

        return RateCard::where('courier_service_id', $serviceId)->where('status', 'active')->where('valid_from', '<=', $d)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $d))->first();
    }

    /** @return array{freight_minor: int, cod_minor: int, surcharge_minor: int, tax_minor: int, total_minor: int, zone: string, lines: array}|null */
    public static function price(RateCard $card, ?string $zone, string $direction, int $grams, int $codMinor, bool $remote = false): ?array
    {
        $slabs = $zone ? RateCardSlab::where('rate_card_id', $card->id)->where('zone', $zone)->where('direction', $direction)->orderBy('base_weight_g')->get() : collect();
        if ($slabs->isEmpty() && strlen((string) $zone) === 2) {
            $slabs = RateCardSlab::where('rate_card_id', $card->id)->where('zone', 'INT')->where('direction', $direction)->orderBy('base_weight_g')->get();
        }
        if ($slabs->isEmpty()) {
            return null;
        }
        $slab = $slabs->last(fn ($s) => $s->base_weight_g <= $grams) ?? $slabs->first();
        $steps = max(0, (int) ceil(($grams - $slab->base_weight_g) / $slab->step_weight_g));
        $freight = $slab->base_price_minor + $steps * $slab->step_price_minor;
        $extra = ['fuel' => intdiv($freight * $card->fuel_bp + 5000, 10000)];
        foreach (RateCardSurcharge::where('rate_card_id', $card->id)->get() as $s) {
            $c = $s->condition ?? [];
            if ((! empty($c['remote']) && ! $remote) || (! empty($c['zones']) && ! in_array($zone, $c['zones'], true)) || ($grams < ($c['min_weight_g'] ?? 0))) {
                continue;
            }
            $extra[$s->code] = match ($s->calculation) {
                'fixed' => $s->value, 'percent' => intdiv($freight * $s->value + 5000, 10000), 'per_kg' => (int) round($s->value * $grams / 1000)
            };
        }
        $cod = $codMinor > 0 && $direction === 'forward' ? max($card->cod_fixed_minor, intdiv($codMinor * $card->cod_bp + 5000, 10000)) : 0;
        $surcharge = array_sum($extra);
        $tax = intdiv(($freight + $surcharge + $cod) * $card->gst_bp + 5000, 10000);

        return ['freight_minor' => $freight, 'cod_minor' => $cod, 'surcharge_minor' => $surcharge, 'tax_minor' => $tax, 'total_minor' => $freight + $surcharge + $cod + $tax, 'zone' => $zone, 'lines' => array_filter($extra)];
    }
}
