<?php

namespace App\Modules\Orders;

use App\Models\PostalCode;
use App\Modules\Connectors\Channels\IndianStates;
use App\Support\Phone;

final class AddressCheck
{
    /** @return array{quality: string, issues: list<array{field: string, level: string, message: string}>, city: ?string, state: ?string} */
    public static function assess(array $a): array
    {
        $i = [];
        $bad = function (string $field, string $message, string $level = 'invalid') use (&$i) {
            $i[] = ['field' => $field, 'level' => $level, 'message' => $message];
        };
        $country = $a['country'] ?? 'IN';
        $city = $a['city'] ?? null;
        $state = $a['state'] ?? null;
        $phone = $a['phone'] ?? $a['phone_e164'] ?? null;
        if (! Phone::e164($phone, $country)) {
            $bad('phone', $phone ? 'The phone number is not valid.' : 'The phone number is missing.');
        }
        $line = trim(($a['line1'] ?? '').' '.($a['line2'] ?? ''));
        if (mb_strlen(preg_replace('/[^\p{L}\p{N}]/u', '', $line)) < 8) {
            $bad('line1', 'The address is too short. Ask for house number, street and area.', 'warning');
        } elseif (! preg_match('/\d/', $line) && empty($a['landmark'])) {
            $bad('line1', 'There is no house number or landmark.', 'warning');
        }
        if (preg_match('/(.)\1{5,}|asdf|qwer|\btest\b/iu', $line.' '.($a['name'] ?? ''))) {
            $bad('line1', 'The address looks made up.', 'warning');
        }
        if ($country === 'IN') {
            $pin = preg_replace('/\D/', '', (string) ($a['postal_code'] ?? ''));
            $p = strlen($pin) === 6 ? PostalCode::where('country', 'IN')->where('code', $pin)->first() : null;
            if (! $p) {
                $bad('postal_code', $pin === '' ? 'The pincode is missing.' : (strlen($pin) === 6 ? 'This pincode is not in the India Post list.' : 'A pincode has 6 digits.'), strlen($pin) === 6 ? 'warning' : 'invalid');
            } else {
                $city = $city ?: $p->city;
                if ($state && $p->state && IndianStates::key($state) !== IndianStates::key($p->state)) {
                    $bad('state', "Pincode $pin is in {$p->state}, not $state.", 'warning');
                }
                $state = $state ?: $p->state;
            }
        } elseif (empty($a['postal_code'])) {
            $bad('postal_code', 'The postal code is missing.', 'warning');
        }
        $levels = array_column($i, 'level');

        return ['quality' => in_array('invalid', $levels, true) ? 'invalid' : ($levels ? 'warning' : 'ok'), 'issues' => $i, 'city' => $city, 'state' => $state];
    }
}
