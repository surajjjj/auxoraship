<?php

namespace App\Modules\Connectors\Couriers;

use App\Models\ProviderRequest;
use App\Modules\Connectors\CourierAdapter;
use App\Modules\Connectors\Result;

/**
 * Auxoraship's own test courier. It never contacts anyone and moves no parcels. Numbers start with TEST, and shipments are marked is_test everywhere.
 * Special pincodes for trying failures: 999001 not serviceable, 999002 refused, 999003 no clear answer.
 */
final class TestCourier extends CourierAdapter
{
    protected const PER_MINUTE = 6000;

    public static function code(): string
    {
        return 'test_courier';
    }

    public static function fields(): array
    {
        return [];
    }

    public static function services(): array
    {
        return [
            ['code' => 'TEST-SURFACE', 'name' => 'Test Surface', 'mode' => 'surface', 'cod' => true, 'reverse' => true, 'multi' => true, 'max_weight_g' => 30000, 'divisor' => 5000],
            ['code' => 'TEST-AIR', 'name' => 'Test Air', 'mode' => 'air', 'cod' => true, 'reverse' => false, 'multi' => true, 'max_weight_g' => 10000, 'divisor' => 5000],
            ['code' => 'TEST-ABROAD', 'name' => 'Test Abroad', 'mode' => 'international', 'cod' => false, 'reverse' => false, 'multi' => true, 'max_weight_g' => 30000, 'divisor' => 5000],
        ];
    }

    private function note(string $op, array $request, array $response): string
    {
        return ProviderRequest::create(['integration_account_id' => $this->account->id, 'operation' => $op, 'method' => 'TEST', 'url' => 'test://no-courier-was-contacted',
            'request_redacted' => $request, 'response_status' => 200, 'response_redacted' => $response, 'duration_ms' => 0])->id;
    }

    public function check(): Result
    {
        return Result::ok();
    }

    public function serviceability(string $from, string $to, string $direction): Result
    {
        $ok = $to !== '999001';

        return Result::ok(['serviceable' => $ok, 'prepaid' => $ok, 'cod' => $ok]);
    }

    public function rates(array $q): Result
    {
        $quotes = [];
        foreach ($q['services'] as $code) {
            if ($q['to'] === '999001') {
                $quotes[] = ['service_code' => $code, 'status' => 'not_serviceable', 'error' => 'Test: this pincode is not served.'];

                continue;
            }
            if ($code === 'TEST-ABROAD') {
                $freight = 90000 + (max(1, (int) ceil($q['chargeable_g'][$code] / 500)) - 1) * 45000;
                $quotes[] = ['service_code' => $code, 'status' => 'quoted', 'freight_minor' => $freight, 'cod_minor' => 0, 'surcharge_minor' => 0, 'tax_minor' => 0, 'total_minor' => $freight, 'eta_days' => 7];

                continue;
            }
            $steps = max(1, (int) ceil($q['chargeable_g'][$code] / 500));
            $far = $q['from'][0] === $q['to'][0] ? 1 : 1.5;
            $freight = (int) round(($code === 'TEST-AIR' ? 6500 : 4000) * $far + ($steps - 1) * ($code === 'TEST-AIR' ? 5500 : 3000));
            $cod = $q['payment_method'] === 'cod' ? max(3000, (int) round($q['cod_minor'] * 0.02)) : 0;
            $tax = (int) round(($freight + $cod) * 0.18);
            $quotes[] = ['service_code' => $code, 'status' => 'quoted', 'freight_minor' => $freight, 'cod_minor' => $cod, 'surcharge_minor' => 0, 'tax_minor' => $tax, 'total_minor' => $freight + $cod + $tax, 'eta_days' => $code === 'TEST-AIR' ? 2 : ($far > 1 ? 5 : 3)];
        }

        return Result::ok(['quotes' => $quotes]);
    }

    public function book(array $s): Result
    {
        $pin = $s['to']['postal_code'];
        if ($pin === '999002') {
            return Result::refused('provider_refused', 'Test: the courier refused this booking.', $this->note('book', ['reference' => $s['reference']], ['status' => 'refused']));
        }
        if ($pin === '999003') {
            return Result::unknown('Test: the courier did not answer in time.', $this->note('book', ['reference' => $s['reference']], ['status' => 'timeout']));
        }
        $awbs = array_map(fn ($i) => 'TEST'.strtoupper(substr(hash('sha256', $this->account->id.$s['reference'].$i), 0, 10)), array_keys($s['packages']));

        return Result::ok(['awbs' => $awbs, 'provider_ref' => 'TEST-'.$s['reference']], $this->note('book', ['reference' => $s['reference']], ['awbs' => $awbs]));
    }

    public function bookReturn(array $s): Result
    {
        return $this->book($s);
    }

    public function resolve(array $s, \DateTimeInterface $attemptedAt): Result
    {
        return Result::unknown('Test: still no answer.');
    }

    public function pickup(array $p): Result
    {
        return Result::ok(['pickup_id' => 'TEST-PICKUP-'.substr(sha1(json_encode($p)), 0, 6)]);
    }

    public function cancel(string $awb, ?string $providerRef, bool $reverse = false): Result
    {
        return Result::ok();
    }

    public function track(string $awb): Result
    {
        return Result::refused('no_updates', 'The test courier has no scans of its own. Use "Add test scan" on the shipment.');
    }

    public function ndr(string $awb, string $action, array $data): Result
    {
        return Result::ok();
    }
}
