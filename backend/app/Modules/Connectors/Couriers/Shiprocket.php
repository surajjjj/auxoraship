<?php

namespace App\Modules\Connectors\Couriers;

use App\Modules\Connectors\CourierAdapter;
use App\Modules\Connectors\LoginFailed;
use App\Modules\Connectors\Result;
use App\Support\Phone;
use Carbon\CarbonImmutable;

/**
 * Shiprocket, an aggregator: every courier inside the Shiprocket account becomes a service here. Built from https://apidocs.shiprocket.in
 * Every call acts on the real account, because Shiprocket has no test address. The provider reference is the Shiprocket shipment id.
 */
final class Shiprocket extends CourierAdapter
{
    private const BASE = 'https://apiv2.shiprocket.in/v1/external';

    protected const PER_MINUTE = 300;

    public static function code(): string
    {
        return 'shiprocket';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'email', 'label' => 'API user email', 'type' => 'text', 'required' => true, 'help' => 'Create an API user in Shiprocket under Settings, API, Configure. It is not your own login.'],
            ['key' => 'password', 'label' => 'API user password', 'type' => 'password', 'required' => true],
        ];
    }

    public static function services(): array
    {
        return [];
    }

    public static function needsWarehouse(): bool
    {
        return true;
    }

    private function call(string $op, string $method, string $path, array $o = [])
    {
        if (! $this->live()) {
            throw new LoginFailed('Shiprocket has no test address. Connect it as a live account.');
        }
        $token = $this->token(function () {
            $r = $this->http->call('login', 'POST', self::BASE.'/auth/login', ['secret' => true, 'json' => ['email' => $this->credential('email'), 'password' => $this->credential('password')]]);
            if (! $r->ok() || ! $r->json('token')) {
                throw new LoginFailed('Shiprocket did not accept the login: '.($r->json('message') ?? $r->error ?? 'error '.$r->status), in_array($r->status, [400, 401, 403], true));
            }

            // The token lives ten days. It is renewed after nine.
            return [$r->json('token'), 9 * 86400];
        });

        return $this->http->call($op, $method, self::BASE.$path, $o + ['headers' => ['Authorization' => 'Bearer '.$token]]);
    }

    public function check(): Result
    {
        $r = $this->call('check', 'GET', '/account/details/wallet-balance');

        return $r->ok() && $r->json('data.balance_amount') !== null ? Result::ok([], $r->requestId) : $r->failure($r->ok() ? 'Shiprocket answered without the wallet balance.' : '');
    }

    public function wallet(): Result
    {
        $r = $this->call('wallet', 'GET', '/account/details/wallet-balance');

        return $r->ok() && $r->json('data.balance_amount') !== null ? Result::ok(['balance_minor' => self::minor($r->json('data.balance_amount'))], $r->requestId) : $r->failure($r->ok() ? 'Shiprocket sent no balance.' : '');
    }

    public function accountServices(): ?Result
    {
        $r = $this->call('couriers', 'GET', '/courier/courierListWithCounts', ['query' => ['type' => 'active']]);
        if (! $r->ok() || ! is_array($r->json('courier_data'))) {
            return $r->failure($r->ok() ? 'Shiprocket did not send its courier list.' : '');
        }

        return Result::ok(['services' => array_map(fn ($c) => ['code' => (string) $c['id'], 'name' => (string) $c['name'], 'mode' => preg_match('/\b(air|express)\b/i', $c['name']) ? 'air' : 'surface', 'cod' => true, 'reverse' => true, 'multi' => false, 'max_weight_g' => null, 'divisor' => 5000],
            array_values(array_filter($r->json('courier_data'), fn ($c) => ! empty($c['id']) && ! empty($c['name']))))], $r->requestId);
    }

    public function rates(array $q): Result
    {
        $p = $q['packages'][0];
        $rev = $q['direction'] === 'reverse';
        $r = $this->call('rates', 'GET', '/courier/serviceability/', ['query' => ['pickup_postcode' => $q['from'], 'delivery_postcode' => $q['to'], 'weight' => round($p['weight_g'] / 1000, 3), 'cod' => $q['payment_method'] === 'cod' && ! $rev ? 1 : 0, 'declared_value' => self::rupees($q['value_minor']),
            'is_return' => $rev ? 1 : 0, 'length' => (int) ceil($p['length_mm'] / 10), 'breadth' => (int) ceil($p['width_mm'] / 10), 'height' => (int) ceil($p['height_mm'] / 10)]]);
        // Shiprocket answers 404 when no courier serves the pair.
        if (! $r->ok() && $r->status !== 404) {
            return $r->failure();
        }
        $by = collect($r->ok() ? $r->json('data.available_courier_companies', []) : [])->keyBy(fn ($x) => (string) ($x['courier_company_id'] ?? ''));

        return Result::ok(['quotes' => array_map(function ($code) use ($by) {
            $x = $by->get($code);
            if (! $x || ! empty($x['blocked']) || ! isset($x['rate'])) {
                return ['service_code' => $code, 'status' => 'not_serviceable', 'error' => 'This courier does not serve this pincode pair through Shiprocket.'];
            }
            $total = self::minor($x['rate']);
            $cod = min($total, self::minor($x['cod_charges'] ?? 0));

            return ['service_code' => $code, 'status' => 'quoted', 'freight_minor' => $total - $cod, 'cod_minor' => $cod, 'surcharge_minor' => 0, 'tax_minor' => 0, 'total_minor' => $total,
                'eta_days' => is_numeric($x['estimated_delivery_days'] ?? null) ? (int) $x['estimated_delivery_days'] : null, 'chargeable_g' => ($x['charge_weight'] ?? 0) > 0 ? (int) round($x['charge_weight'] * 1000) : null];
        }, $q['services'])], $r->requestId);
    }

    public function registerWarehouse(array $w): Result
    {
        if (empty($w['email'])) {
            return Result::refused('email_needed', 'Shiprocket needs an email for each pickup location. Add your support email under Settings, Company.');
        }
        $name = mb_substr($w['provider_name'], 0, 36);
        $r = $this->call('warehouses', 'GET', '/settings/company/pickup', ['query' => ['search' => $name]]);
        foreach ($r->ok() ? (array) $r->json('data.shipping_address', []) : [] as $old) {
            if (($old['pickup_location'] ?? '') === $name) {
                return (string) ($old['pin_code'] ?? '') === (string) $w['postal_code'] ? Result::ok(['location_id' => $name], $r->requestId) : Result::refused('name_taken', "Shiprocket already has a pickup location \"$name\" at another pincode. Rename one of them.", $r->requestId);
            }
        }
        $r = $this->call('warehouse', 'POST', '/settings/company/addpickup', ['json' => array_filter(['pickup_location' => $name, 'name' => $w['name'], 'email' => $w['email'], 'phone' => Phone::local($w['phone']), 'address' => $w['line1'], 'address_2' => $w['line2'], 'city' => $w['city'], 'state' => $w['state'],
            'country' => 'India', 'pin_code' => $w['postal_code']])]);

        return $r->ok() && $r->json('success') === true ? Result::ok(['location_id' => $name], $r->requestId) : $r->failure($r->ok() ? 'Shiprocket did not register the pickup location.' : '');
    }

    public function book(array $s): Result
    {
        if (count($s['packages']) > 1) {
            return Result::refused('single_box_only', 'Multi-box booking with Shiprocket is not built. Make one shipment for each box.');
        }
        [$first, $last] = array_pad(explode(' ', trim($s['to']['name']), 2), 2, '');
        $cod = $s['payment_method'] === 'cod';

        return $this->create($s, '/orders/create/adhoc', array_filter(['pickup_location' => $s['from']['location_id'], 'payment_method' => $cod ? 'COD' : 'Prepaid', 'shipping_is_billing' => true, 'billing_customer_name' => $first, 'billing_last_name' => $last,
            'billing_email' => $s['to']['email'] ?: (string) $s['from']['email'], 'billing_address' => $s['to']['line1'], 'billing_address_2' => $s['to']['line2'], 'billing_city' => mb_substr($s['to']['city'], 0, 30), 'billing_state' => $s['to']['state'], 'billing_country' => 'India',
            'billing_pincode' => $s['to']['postal_code'], 'billing_phone' => Phone::local($s['to']['phone']), 'ewaybill_no' => $s['eway_bill'], 'invoice_number' => $s['invoice_number'], 'invoice_date' => $s['invoice_date'],
            // What the buyer still has to pay is the total less what was already paid.
            'partial_cod_collected' => $cod && $s['cod_minor'] < $s['value_minor'] ? self::rupees($s['value_minor'] - $s['cod_minor']) : null], fn ($v) => $v !== null), false);
    }

    public function bookReturn(array $s): Result
    {
        [$first, $last] = array_pad(explode(' ', trim($s['from']['name']), 2), 2, '');

        return $this->create($s, '/orders/create/return', array_filter(['payment_method' => 'Prepaid', 'pickup_customer_name' => $first, 'pickup_last_name' => $last, 'pickup_address' => $s['from']['line1'], 'pickup_address_2' => $s['from']['line2'], 'pickup_city' => mb_substr($s['from']['city'], 0, 30),
            'pickup_state' => $s['from']['state'], 'pickup_country' => 'India', 'pickup_pincode' => $s['from']['postal_code'], 'pickup_email' => $s['from']['email'] ?: (string) $s['to']['email'], 'pickup_phone' => Phone::local($s['from']['phone']), 'shipping_customer_name' => $s['to']['name'],
            'shipping_address' => $s['to']['line1'], 'shipping_address_2' => $s['to']['line2'], 'shipping_city' => mb_substr($s['to']['city'], 0, 30), 'shipping_state' => $s['to']['state'], 'shipping_country' => 'India', 'shipping_pincode' => $s['to']['postal_code'],
            'shipping_phone' => Phone::local($s['to']['phone'])], fn ($v) => $v !== null), true);
    }

    /** Two steps: the order, then the AWB. Money is taken only in the second. */
    private function create(array $s, string $path, array $body, bool $return): Result
    {
        $p = $s['packages'][0];
        $items = [];
        foreach ($s['items'] as $n => $i) {
            // Shiprocket refuses the same SKU twice in one order.
            $sku = mb_substr(($i['sku'] ?? '') ?: 'ITEM-'.($n + 1), 0, 45);
            $sku = isset($items[$sku]) ? "$sku-".($n + 1) : $sku;
            $net = $i['price_minor'] * $i['quantity'] - $i['tax_minor'];
            $items[$sku] = array_filter(['sku' => $sku, 'name' => mb_substr(strip_tags($i['name']), 0, 200), 'units' => $i['quantity'], 'selling_price' => self::rupees($i['price_minor']), 'tax' => $net > 0 ? round($i['tax_minor'] * 100 / $net, 1) : 0, 'hsn' => $i['hsn']], fn ($v) => $v !== null);
        }
        $r = $this->call('order', 'POST', $path, ['json' => ['order_id' => $s['reference'], 'order_date' => CarbonImmutable::now('Asia/Kolkata')->format('Y-m-d H:i')] + $body + ['order_items' => array_values($items), 'sub_total' => self::rupees($s['value_minor']),
            'length' => max(0.5, round($p['length_mm'] / 10, 1)), 'breadth' => max(0.5, round($p['width_mm'] / 10, 1)), 'height' => max(0.5, round($p['height_mm'] / 10, 1)), 'weight' => round($p['weight_g'] / 1000, 3)]]);
        $order = $r->json('order_id');
        $shipment = $r->json('shipment_id');
        if (! $r->ok()) {
            return $r->failure();
        }
        if (! $order || ! $shipment) {
            return Result::refused('provider_refused', (string) ($r->json('message') ?? 'Shiprocket did not make the order.'), $r->requestId);
        }
        if ($r->json('awb_code')) {
            if ((string) $r->json('courier_company_id') === $s['service_code']) {
                return Result::ok(['awbs' => [(string) $r->json('awb_code')], 'provider_ref' => (string) $shipment], $r->requestId);
            }

            return $this->undo($order, 'Shiprocket gave the parcel to '.$r->json('courier_name').' by its own rule. Switch off automatic AWB assignment in Shiprocket.', $r->requestId);
        }
        $a = $this->call('book', 'POST', '/courier/assign/awb', ['timeout' => 60, 'json' => ['shipment_id' => $shipment, 'courier_id' => (int) $s['service_code'], 'is_return' => $return ? 1 : 0]]);
        $awb = $a->json('response.data.awb_code');
        if ($a->ok() && (int) $a->json('awb_assign_status') === 1 && $awb) {
            return Result::ok(['awbs' => [(string) $awb], 'provider_ref' => (string) $shipment, 'chargeable_g' => ($a->json('response.data.applied_weight') ?? 0) > 0 ? (int) round($a->json('response.data.applied_weight') * 1000) : null], $a->requestId);
        }
        if (! $a->ok() && ($f = $a->failure())->status === 'unknown') {
            return $f;
        }
        if ($a->ok() && $a->json('awb_assign_status') === null && $a->json('status_code') === null) {
            return Result::unknown('Shiprocket has not said whether the AWB was given.', $a->requestId);
        }
        $why = $a->json('response.data.awb_assign_error') ?? $a->json('message') ?? 'Shiprocket gave no AWB for this courier.';

        return $this->undo($order, is_string($why) ? $why : json_encode($why), $a->requestId);
    }

    /** The order was made but nothing is shipped with it. It is cancelled, so that nobody ships it by hand as well. */
    private function undo(int|string $order, string $why, ?string $requestId): Result
    {
        $c = $this->call('cancel_order', 'POST', '/orders/cancel', ['json' => ['ids' => [(int) $order]]]);

        return $c->ok() ? Result::refused('provider_refused', $why, $requestId) : Result::unknown("$why The order is still open in Shiprocket; cancel it there.", $requestId);
    }

    public function resolve(array $s, \DateTimeInterface $attemptedAt): Result
    {
        $r = $this->call('find', 'GET', '/orders', ['query' => ['search' => $s['reference']]]);
        if (! $r->ok()) {
            return $r->failure();
        }
        $o = collect((array) $r->json('data', []))->firstWhere('channel_order_id', $s['reference']);
        $x = $o['shipments'][0] ?? [];
        if (! empty($x['awb'])) {
            return Result::ok(['awbs' => [(string) $x['awb']], 'provider_ref' => (string) $x['id']], $r->requestId);
        }
        if (now()->diffInMinutes($attemptedAt, true) < 10) {
            return Result::unknown('Shiprocket has not confirmed this shipment yet.', $r->requestId);
        }
        if (! $o || (int) ($o['status_code'] ?? 0) === 5) {
            return Result::refused('not_booked', 'Shiprocket has no shipment with this number.', $r->requestId);
        }
        $undone = $this->undo($o['id'], 'The order had no AWB.', $r->requestId);

        return $undone->status === 'refused' ? Result::refused('not_booked', 'The order had no AWB, so it was cancelled in Shiprocket.', $r->requestId) : $undone;
    }

    public function label(string $awb, ?string $providerRef): Result
    {
        if (! $providerRef) {
            return Result::refused('no_label', 'The Shiprocket shipment number is not known.');
        }
        $r = $this->call('label', 'POST', '/courier/generate/label', ['json' => ['shipment_id' => [(int) $providerRef]]]);

        return $r->ok() && (int) $r->json('label_created') === 1 && $r->json('label_url') ? FileFetch::pdf($r->json('label_url'), $r->requestId) : $r->failure($r->ok() ? (string) $r->json('response', 'Shiprocket made no label.') : '');
    }

    public function pickup(array $p): Result
    {
        $done = 0;
        $token = null;
        foreach ($p['shipments'] as $s) {
            $r = $this->call('pickup', 'POST', '/courier/generate/pickup', ['json' => ['shipment_id' => [(int) $s['ref']], 'pickup_date' => [$p['date']]]]);
            $queued = $r->status === 400 && str_contains(strtolower((string) $r->json('message')), 'already in pickup queue');
            if (! $queued && (! $r->ok() || (int) $r->json('pickup_status') !== 1)) {
                $f = $r->failure($r->ok() ? (string) $r->json('message', 'Shiprocket did not take the pickup request.') : '');

                return $done ? Result::unknown("$done of ".count($p['shipments']).' parcels are booked for pickup, then: '.$f->message, $r->requestId) : $f;
            }
            $token ??= $r->json('response.pickup_token_number');
            $done++;
        }

        return Result::ok(['pickup_id' => mb_substr((string) ($token ?: $p['date']), 0, 100)], $r->requestId ?? null);
    }

    public function cancel(string $awb, ?string $providerRef, bool $reverse = false): Result
    {
        // Shiprocket cancels in the background, so the shipment itself is asked before and after.
        if ($done = $this->cancelled($awb, $providerRef)) {
            return $done;
        }
        $r = $this->call('cancel', 'POST', '/orders/cancel/shipment/awbs', ['json' => ['awbs' => [$awb]]]);

        return $r->ok() ? ($this->cancelled($awb, $providerRef) ?? Result::unknown('Shiprocket is still working on the cancellation. Cancel again in a minute to see the answer.', $r->requestId)) : $r->failure();
    }

    /** A cancelled shipment has the status 8 or 45, or has lost its AWB. */
    private function cancelled(string $awb, ?string $providerRef): ?Result
    {
        $x = $providerRef ? $this->call('cancel_check', 'GET', '/shipments/'.rawurlencode($providerRef)) : null;

        return $x?->ok() && $x->json('data.id') && ((string) $x->json('data.awb') !== $awb || in_array((int) $x->json('data.status'), [8, 45], true)) ? Result::ok([], $x->requestId) : null;
    }

    public function track(string $awb): Result
    {
        return $this->trackMany([$awb])[$awb];
    }

    public function trackMany(array $awbs): array
    {
        $out = [];
        foreach (array_chunk($awbs, 50) as $chunk) {
            $r = $this->call('track', 'POST', '/courier/track/awbs', ['json' => ['awbs' => array_map('strval', $chunk)]]);
            foreach ($chunk as $a) {
                $t = $r->ok() ? ($r->json()[$a]['tracking_data'] ?? null) : null;
                $out[$a] = ! $r->ok() ? $r->failure() : ($t && ! empty($t['shipment_status']) ? Result::ok(['events' => self::events($t), 'promised_on' => substr((string) ($t['etd'] ?? ''), 0, 10) ?: null], $r->requestId)
                    : Result::refused('not_found', 'Shiprocket has no tracking for this AWB yet.', $r->requestId));
            }
        }

        return $out;
    }

    private static function events(array $t): array
    {
        $events = array_values(array_filter(array_map(fn ($e) => ['status' => (string) ($e['sr-status-label'] ?? $e['activity'] ?? ''), 'text' => (string) ($e['activity'] ?? ''), 'code' => is_numeric($e['sr-status'] ?? null) ? (string) $e['sr-status'] : null, 'remarks' => null, 'location' => $e['location'] ?? null,
            'at' => self::ist($e['date'] ?? null), 'canonical' => self::map(is_numeric($e['sr-status'] ?? null) ? (int) $e['sr-status'] : 0)], (array) ($t['shipment_track_activities'] ?? [])), fn ($e) => $e['at']));
        $now = self::map((int) $t['shipment_status']);
        // The scan list can lag behind the status, or carry no numbers. Then the status itself is the newest event.
        if ($now !== 'info' && ! in_array($now, array_column($events, 'canonical'), true)) {
            $x = $t['shipment_track'][0] ?? [];
            $at = $events ? max(array_column($events, 'at')) : self::ist($now === 'delivered' ? ($x['delivered_date'] ?? null) : ($x['pickup_date'] ?? null));
            $events[] = ['status' => (string) $t['shipment_status'], 'text' => (string) ($x['current_status'] ?? ''), 'code' => (string) $t['shipment_status'], 'remarks' => null, 'location' => null, 'at' => $at ?? now()->utc()->toIso8601ZuluString(), 'canonical' => $now];
        }

        return $events;
    }

    /** Numbers from https://apidocs.shiprocket.in/guides/tracking-statuses/ */
    public static function map(int $id): string
    {
        return match ($id) {
            42 => 'picked_up', 6, 18, 22, 38, 39, 48, 49, 50, 51, 54, 56, 57, 90 => 'in_transit', 17 => 'out_for_delivery', 7 => 'delivered', 21 => 'ndr', 8, 45 => 'cancelled', 9 => 'rto_initiated', 40, 41, 46, 78 => 'rto_in_transit', 10, 14 => 'rto_delivered',
            12 => 'lost', 24, 25 => 'damaged', default => 'info',
        };
    }

    public function ndr(string $awb, string $action, array $data): Result
    {
        $body = $action === 'return_to_origin' ? ['action' => 'return', 'comments' => $data['note'] ?? 'Return to seller'] : array_filter(['action' => 're-attempt', 'comments' => $data['note'] ?? 'Please deliver again', 'phone' => isset($data['phone']) ? Phone::local($data['phone']) : null,
            'deferred_date' => $data['date'] ?? null, 'address1' => isset($data['address']) ? trim(preg_replace('/\b\d{6}\b|pincode/i', '', $data['address']), ' ,') : null]);
        $r = $this->call('ndr', 'POST', '/ndr/'.rawurlencode($awb).'/action', ['json' => $body]);

        return $r->ok() ? Result::ok(['pending' => $r->status === 202], $r->requestId) : $r->failure();
    }

    public static function webhookHelp(): string
    {
        return 'In Shiprocket, open Settings, API, Webhooks. Paste this URL, keep x-api-key, and paste the secret as the token. Shiprocket refuses an address that contains its own name, sr or kr.';
    }
}
