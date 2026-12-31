<?php

namespace App\Modules\Connectors\Custom;

use App\Modules\Connectors\CourierAdapter;
use App\Modules\Connectors\Couriers\FileFetch;
use App\Modules\Connectors\Result;

/** A courier connected through the integration builder, for example DTDC or XpressBees once their API document is at hand. */
final class CustomCourier extends CourierAdapter
{
    protected const CHECK_URL = true;

    public static function code(): string
    {
        return 'custom';
    }

    public static function fields(): array
    {
        return [];
    }

    public static function services(): array
    {
        return [];
    }

    private function api(): CustomHttp
    {
        return CustomHttp::for($this->account, $this->http);
    }

    public function check(): Result
    {
        $api = $this->api();
        if (! $api->has('check')) {
            return Result::refused('no_check', 'Add a "check" step to this connector: a call that needs the login and books nothing.');
        }
        $r = $api->run('check');

        return $api->succeeded('check', $r) ? Result::ok([], $r->requestId) : $r->failure();
    }

    public function rates(array $q): Result
    {
        $api = $this->api();
        if (! $api->has('rates')) {
            return parent::rates($q);
        }
        $quotes = [];
        foreach ($q['services'] as $code) {
            $r = $api->run('rates', $q + ['service_code' => $code, 'weight_g' => $q['chargeable_g'][$code]]);
            $m = $api->succeeded('rates', $r) ? Mapper::read($r->json() ?? [], $api->definition['operations']['rates']['response'] ?? []) : [];
            $quotes[] = isset($m['total_minor']) ? $m + ['service_code' => $code, 'status' => 'quoted', 'freight_minor' => $m['total_minor'], 'cod_minor' => 0, 'surcharge_minor' => 0, 'tax_minor' => 0] : ['service_code' => $code, 'status' => 'error', 'error' => $r->ok() ? 'No price came back.' : $r->failure()->message];
        }

        return Result::ok(['quotes' => $quotes]);
    }

    public function book(array $s): Result
    {
        return $this->create('book', $s);
    }

    public function bookReturn(array $s): Result
    {
        return $this->api()->has('book_return') ? $this->create('book_return', $s) : parent::bookReturn($s);
    }

    private function create(string $step, array $s): Result
    {
        $api = $this->api();
        if (! $api->has($step)) {
            return Result::unavailable('This connector has no booking step yet.');
        }
        if (count($s['packages']) > 1) {
            return Result::refused('single_box_only', 'Connectors from the integration builder book one box at a time.');
        }
        $r = $api->run($step, $s + ['package' => $s['packages'][0], 'is_cod' => $s['payment_method'] === 'cod']);
        if (! $r->ok()) {
            return $r->failure();
        }
        if (($e = $api->graphqlErrors($step, $r)) !== null) {
            // Without "data" the call was never carried out. With it, a part may have been, so a person has to look.
            return is_array($r->json()) && ! array_key_exists('data', $r->json()) ? Result::refused('provider_refused', $e, $r->requestId) : Result::unknown($e, $r->requestId);
        }
        $m = Mapper::read($r->json() ?? [], $api->definition['operations'][$step]['response'] ?? []);
        if ($api->succeeded($step, $r) && is_scalar($m['awb'] ?? null) && preg_match('/^[A-Za-z0-9\-\/]{5,40}$/', (string) $m['awb'])) {
            return Result::ok(['awbs' => [(string) $m['awb']], 'provider_ref' => isset($m['provider_ref']) ? (string) $m['provider_ref'] : null], $r->requestId);
        }
        // The rule for a refusal must match; otherwise the answer is treated as unclear, never as booked.
        $refused = ! empty($api->definition['operations'][$step]['success']) && $r->json() !== null && empty($m['awb']);

        return $refused ? Result::refused('provider_refused', (string) ($m['error'] ?? 'The courier refused the booking.'), $r->requestId) : Result::unknown('The answer had no AWB in the expected place.', $r->requestId);
    }

    public function label(string $awb, ?string $providerRef): Result
    {
        $api = $this->api();
        if (! $api->has('label')) {
            return parent::label($awb, $providerRef);
        }
        $r = $api->run('label', ['awb' => $awb, 'provider_ref' => $providerRef]);
        if (! $r->ok()) {
            return $r->failure();
        }
        $url = Mapper::read($r->json() ?? [], $api->definition['operations']['label']['response'] ?? [])['url'] ?? null;

        return $url ? FileFetch::pdf($url, $r->requestId) : FileFetch::accept($r->body, $r->requestId);
    }

    public function cancel(string $awb, ?string $providerRef, bool $reverse = false): Result
    {
        $api = $this->api();
        if (! $api->has('cancel')) {
            return Result::unavailable('This connector has no cancel step. Cancel in the courier panel.');
        }
        $r = $api->run('cancel', ['awb' => $awb, 'provider_ref' => $providerRef]);

        return $api->succeeded('cancel', $r) ? Result::ok([], $r->requestId) : ($r->ok() ? Result::refused('cancel_refused', 'The courier did not confirm the cancellation.', $r->requestId) : $r->failure());
    }

    public function track(string $awb): Result
    {
        $api = $this->api();
        if (! $api->has('track')) {
            return Result::unavailable('This connector has no tracking step.');
        }
        $r = $api->run('track', ['awb' => $awb]);
        if (! $api->succeeded('track', $r)) {
            return $r->failure();
        }
        $op = $api->definition['operations']['track'];
        $list = ($op['list'] ?? '') === '' ? [$r->json()] : (array) $r->json($op['list'], []);
        $events = [];
        foreach ($list as $e) {
            $m = Mapper::read((array) $e, $op['event'] ?? []);
            if (! empty($m['status']) && ! empty($m['at'])) {
                $events[] = $m + ['text' => $m['status'], 'code' => null, 'remarks' => null, 'location' => null, 'canonical' => $op['status_map'][$m['status']] ?? 'info'];
            }
        }

        return Result::ok(['events' => $events], $r->requestId);
    }

    public function ndr(string $awb, string $action, array $data): Result
    {
        $api = $this->api();
        if (! $api->has("ndr_$action")) {
            return parent::ndr($awb, $action, $data);
        }
        $r = $api->run("ndr_$action", ['awb' => $awb] + $data);

        return $api->succeeded("ndr_$action", $r) ? Result::ok([], $r->requestId) : $r->failure();
    }
}
