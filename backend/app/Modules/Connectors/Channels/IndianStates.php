<?php

namespace App\Modules\Connectors\Channels;

final class IndianStates
{
    /** ISO 3166-2 letters => [name, GST state code] */
    public const ALL = [
        'AP' => ['Andhra Pradesh', '37'], 'AR' => ['Arunachal Pradesh', '12'], 'AS' => ['Assam', '18'], 'BR' => ['Bihar', '10'], 'CT' => ['Chhattisgarh', '22'], 'GA' => ['Goa', '30'], 'GJ' => ['Gujarat', '24'], 'HR' => ['Haryana', '06'],
        'HP' => ['Himachal Pradesh', '02'], 'JK' => ['Jammu and Kashmir', '01'], 'JH' => ['Jharkhand', '20'], 'KA' => ['Karnataka', '29'], 'KL' => ['Kerala', '32'], 'LA' => ['Ladakh', '38'], 'MP' => ['Madhya Pradesh', '23'], 'MH' => ['Maharashtra', '27'],
        'MN' => ['Manipur', '14'], 'ML' => ['Meghalaya', '17'], 'MZ' => ['Mizoram', '15'], 'NL' => ['Nagaland', '13'], 'OR' => ['Odisha', '21'], 'PB' => ['Punjab', '03'], 'RJ' => ['Rajasthan', '08'], 'SK' => ['Sikkim', '11'], 'TN' => ['Tamil Nadu', '33'],
        'TS' => ['Telangana', '36'], 'TR' => ['Tripura', '16'], 'UK' => ['Uttarakhand', '05'], 'UP' => ['Uttar Pradesh', '09'], 'WB' => ['West Bengal', '19'], 'AN' => ['Andaman and Nicobar Islands', '35'], 'CH' => ['Chandigarh', '04'],
        'DN' => ['Dadra and Nagar Haveli and Daman and Diu', '26'], 'DD' => ['Dadra and Nagar Haveli and Daman and Diu', '26'], 'DL' => ['Delhi', '07'], 'LD' => ['Lakshadweep', '31'], 'PY' => ['Puducherry', '34'],
    ];

    public static function name(?string $s, string $country = 'IN'): ?string
    {
        return $country === 'IN' ? (self::ALL[strtoupper((string) $s)][0] ?? ($s ?: null)) : ($s ?: null);
    }

    public static function key(?string $s): string
    {
        $k = preg_replace('/[^a-z]/', '', str_replace('&', 'and', strtolower((string) $s)));

        return ['orissa' => 'odisha', 'newdelhi' => 'delhi', 'nctofdelhi' => 'delhi', 'pondicherry' => 'puducherry', 'uttaranchal' => 'uttarakhand', 'thedadraandnagarhavelianddamananddiu' => 'dadraandnagarhavelianddamananddiu'][$k] ?? $k;
    }

    /** Two letters of an Indian state, from its name or its letters. */
    public static function iso(?string $state): ?string
    {
        foreach (self::ALL as $iso => [$name]) {
            if (self::key($name) === self::key($state) || $iso === strtoupper(trim((string) $state))) {
                return $iso;
            }
        }

        return null;
    }

    public static function gstCode(?string $state): ?string
    {
        foreach (self::ALL as [$name, $code]) {
            if (self::key($name) === self::key($state)) {
                return $code;
            }
        }

        return null;
    }
}
