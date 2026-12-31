<?php

namespace App\Modules\Rates;

use App\Models\PostalCode;
use App\Modules\Connectors\Channels\IndianStates;

/** The usual Indian zones: A same city, B same state, C metro to metro, D rest of India, E north-east, Jammu and Kashmir, Ladakh, islands. */
final class Zone
{
    private const SPECIAL = ['arunachalpradesh', 'assam', 'manipur', 'meghalaya', 'mizoram', 'nagaland', 'sikkim', 'tripura', 'jammuandkashmir', 'ladakh', 'andamanandnicobarislands', 'lakshadweep'];

    public static function of(string $from, string $to, string $country = 'IN'): ?string
    {
        if ($country !== 'IN') {
            return $country; // Abroad the country is the zone. A rate card line "INT" covers every country without its own line.
        }
        $p = PostalCode::where('country', 'IN')->whereIn('code', [$from, $to])->get()->keyBy('code');
        $a = $p[$from] ?? null;
        $b = $p[$to] ?? null;
        if (! $a || ! $b) {
            return null;
        }
        if ($from === $to || ($a->city && $a->city === $b->city && $a->state === $b->state)) {
            return 'A';
        }
        if ($b->is_remote || in_array(IndianStates::key($b->state), self::SPECIAL, true) || in_array(IndianStates::key($a->state), self::SPECIAL, true)) {
            return 'E';
        }

        return $a->state && $a->state === $b->state ? 'B' : ($a->is_metro && $b->is_metro ? 'C' : 'D');
    }

    public static function remote(string $pin): bool
    {
        return (bool) PostalCode::where('country', 'IN')->where('code', $pin)->value('is_remote');
    }
}
