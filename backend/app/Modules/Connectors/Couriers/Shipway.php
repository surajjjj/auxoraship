<?php

namespace App\Modules\Connectors\Couriers;

use App\Modules\Connectors\Channels\IndianStates;
use App\Modules\Connectors\CourierAdapter;
use App\Modules\Connectors\Result;
use App\Support\Phone;
use Carbon\CarbonImmutable;

/** Shipway, an aggregator: every courier inside the Shipway account becomes a service here. Built from https://apidocs.shipway.com */
final class Shipway extends CourierAdapter
{
    private const BASE = 'https://app.shipway.com/api/';

    public static function code(): string
    {
        return 'shipway';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'email', 'label' => 'Shipway login email', 'type' => 'text', 'required' => true],
            ['key' => 'licence_key', 'label' => 'Licence key', 'type' => 'password', 'required' => true, 'help' => 'Shipway panel, under Profile, Manage Profile.'],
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
        return $this->http->call($op, $method, self::BASE.$path, $o + ['basic' => [$this->credential('email'), $this->credential('licence_key')]]);
    }

    /** Shipway writes true, 1 and "1" for yes, and answers 200 for most refusals. */
    private static function yes(mixed $v): bool
    {
        return in_array($v, [true, 1, '1', 'true'], true);
    }

    private static function no($r, string $else): Result
    {
        return $r->ok() ? Result::refused('provider_refused', is_string($r->json('message')) && $r->json('message') !== '' ? $r->json('message') : $else, $r->requestId) : $r->failure();
    }

    public function check(): Result
    {
        if (! $this->live()) {
            return Result::refused('no_sandbox', 'Shipway has no test address. Connect it as a live account.');
        }
        $r = $this->call('check', 'GET', 'getcarrier');

        return $r->ok() && self::yes($r->json('success')) ? Result::ok([], $r->requestId) : self::no($r, 'Shipway did not accept the login.');
    }

    public function accountServices(): ?Result
    {
        $r = $this->call('couriers', 'GET', 'getcarrier');
        if (! $r->ok() || ! self::yes($r->json('success'))) {
            return self::no($r, 'Shipway did not send its courier list.');
        }
        $list = is_array($r->json('message')) ? $r->json('message') : [];

        return Result::ok(['services' => array_map(fn ($c) => ['code' => (string) $c['id'], 'name' => trim((string) ($c['carrier_title'] ?? '')) ?: (string) $c['name'], 'mode' => preg_match('/\b(air|express)\b/i', $c['name'].' '.($c['carrier_title'] ?? '')) ? 'air' : 'surface',
            'cod' => true, 'reverse' => false, 'multi' => false, 'max_weight_g' => null, 'divisor' => 5000], array_values(array_filter($list, fn ($c) => ! empty($c['id']) && ! empty($c['name']))))], $r->requestId);
    }

    public function rates(array $q): Result
    {
        $p = $q['packages'][0];
        $cod = $q['payment_method'] === 'cod';
        $r = $this->call('rates', 'GET', 'getshipwaycarrierrates', ['query' => ['fromPincode' => $q['from'], 'toPincode' => $q['to'], 'paymentType' => $cod ? 'cod' : 'prepaid', 'length' => (int) ceil($p['length_mm'] / 10), 'breadth' => (int) ceil($p['width_mm'] / 10),
            'height' => (int) ceil($p['height_mm'] / 10), 'weight' => round($p['weight_g'] / 1000, 3), 'shipmentType' => 1]]);
        $s = $this->call('serviceability', 'GET', 'pincodeserviceable', ['query' => ['pincode' => $q['to'], 'payment_type' => $cod ? 'C' : 'P']]);
        if (! $r->ok() && ! $s->ok()) {
            return $r->failure();
        }
        $price = collect($r->ok() && is_array($r->json('rate_card')) ? $r->json('rate_card') : [])->keyBy(fn ($x) => (string) ($x['carrier_id'] ?? ''));
        $serves = $s->ok() && self::yes($s->json('success')) ? array_map(fn ($x) => (string) ($x['carrier_id'] ?? ''), is_array($s->json('message')) ? $s->json('message') : []) : null;

        return Result::ok(['quotes' => array_map(function ($code) use ($price, $serves) {
            $x = $price->get($code);

            return match (true) {
                isset($x['delivery_charge']) => ['service_code' => $code, 'status' => 'quoted', 'freight_minor' => self::minor($x['delivery_charge']), 'cod_minor' => 0, 'surcharge_minor' => 0, 'tax_minor' => 0, 'total_minor' => self::minor($x['delivery_charge']),
                    'zone' => isset($x['zone']) ? (string) $x['zone'] : null, 'chargeable_g' => isset($x['charged_weight']) && $x['charged_weight'] > 0 ? (int) round($x['charged_weight'] * 1000) : null],
                $serves !== null && ! in_array($code, $serves, true) => ['service_code' => $code, 'status' => 'not_serviceable', 'error' => 'This courier does not serve the pincode through Shipway.'],
                default => ['service_code' => $code, 'status' => 'error', 'error' => 'Shipway has no price for this courier. Add your contract as a rate card.'],
            };
        }, $q['services'])], $r->requestId);
    }

    public function registerWarehouse(array $w): Result
    {
        if (empty($w['email'])) {
            return Result::refused('email_needed', 'Shipway needs an email for each warehouse. Add your support email under Settings, Company.');
        }
        // The same warehouse may already be there from an earlier try.
        $r = $this->call('warehouses', 'GET', 'getwarehouses');
        foreach ($r->ok() && is_array($r->json('message')) ? $r->json('message') : [] as $old) {
            if (is_array($old) && ($old['title'] ?? '') === $w['provider_name'] && (string) ($old['pincode'] ?? '') === (string) $w['postal_code'] && ! empty($old['warehouse_id'])) {
                return Result::ok(['location_id' => (string) $old['warehouse_id']], $r->requestId);
            }
        }
        $r = $this->call('warehouse', 'POST', 'warehouse/', ['json' => ['title' => $w['provider_name'], 'company' => $w['provider_name'], 'contact_person_name' => $w['name'], 'email' => $w['email'], 'phone' => '+91-'.Phone::local($w['phone']), 'phone_print' => '',
            'address_1' => $w['line1'], 'address_2' => (string) ($w['line2'] ?? ''), 'city' => $w['city'], 'state' => IndianStates::iso($w['state']) ?? $w['state'], 'country' => 'IN', 'pincode' => $w['postal_code'], 'gst_no' => (string) ($w['gstin'] ?? '')]]);
        $id = $r->json('warehouse_response.warehouse_id');

        return $r->ok() && $id ? Result::ok(['location_id' => (string) $id], $r->requestId) : self::no($r, 'Shipway did not register the warehouse.');
    }

    public function book(array $s): Result
    {
        if (count($s['packages']) > 1) {
            return Result::refused('single_box_only', 'Shipway takes one box for each order. Make one shipment for each box.');
        }
        $p = $s['packages'][0];
        [$first, $last] = array_pad(explode(' ', trim($s['to']['name']), 2), 2, '');
        $who = fn (string $k) => ["{$k}_address" => $s['to']['line1'], "{$k}_address2" => (string) $s['to']['line2'], "{$k}_city" => $s['to']['city'], "{$k}_state" => $s['to']['state'], "{$k}_country" => 'IN', "{$k}_firstname" => $first, "{$k}_lastname" => $last,
            "{$k}_phone" => Phone::local($s['to']['phone']), "{$k}_zipcode" => $s['to']['postal_code']];
        $r = $this->call('book', 'POST', 'v2orders', ['json' => ['order_id' => $s['reference'], 'carrier_id' => (int) $s['service_code'], 'warehouse_id' => $s['from']['location_id'], 'return_warehouse_id' => $s['return_to']['location_id'], 'ewaybill' => (string) $s['eway_bill'],
            'products' => array_map(fn ($i) => ['product' => $i['name'], 'price' => (string) self::rupees($i['price_minor']), 'product_code' => (string) ($i['sku'] ?? ''), 'product_quantity' => (string) $i['quantity'], 'discount' => '0',
                'tax_rate' => (string) self::taxRate($i), 'tax_title' => 'GST'], $s['items']),
            'discount' => '0', 'shipping' => '0', 'order_total' => (string) self::rupees($s['payment_method'] === 'cod' ? $s['cod_minor'] : $s['value_minor']), 'gift_card_amt' => '0', 'taxes' => (string) self::rupees($s['tax_minor']), 'payment_type' => $s['payment_method'] === 'cod' ? 'C' : 'P', 'email' => (string) ($s['to']['email'] ?? '')]
            + $who('billing') + $who('shipping') + ['order_weight' => (string) $p['weight_g'], 'box_length' => (string) ceil($p['length_mm'] / 10), 'box_breadth' => (string) ceil($p['width_mm'] / 10), 'box_height' => (string) ceil($p['height_mm'] / 10),
                'order_date' => CarbonImmutable::now('Asia/Kolkata')->format('Y-m-d H:i:s')]]);
        if (! $r->ok()) {
            return $r->failure();
        }
        $a = $r->json('awb_response');
        if (self::yes($r->json('success')) && self::yes($a['success'] ?? null) && ! empty($a['AWB'])) {
            return Result::ok(['awbs' => [(string) $a['AWB']], 'provider_ref' => $s['reference']] + $this->labelFrom($a['shipping_url'] ?? null, $r->requestId), $r->requestId);
        }
        if ($r->json('success') === false) {
            return self::no($r, 'Shipway refused the order.');
        }
        if (is_array($a) && ($a['success'] ?? null) === false) {
            // The order is in Shipway without an AWB. Take it out again, so that nobody ships it twice.
            $this->call('cancel_order', 'POST', 'Cancelorders/', ['json' => ['order_ids' => [$s['reference']]]]);

            return Result::refused('provider_refused', (string) (is_string($a['message'] ?? null) ? $a['message'] : 'The courier gave no AWB.'), $r->requestId);
        }

        return Result::unknown('Shipway saved the order but sent no AWB.', $r->requestId);
    }

    private static function taxRate(array $i): float
    {
        $net = $i['price_minor'] * $i['quantity'] - $i['tax_minor'];

        return $net > 0 ? round($i['tax_minor'] * 100 / $net, 1) : 0;
    }

    private function labelFrom(?string $url, ?string $requestId): array
    {
        $l = $url ? FileFetch::pdf($url, $requestId) : null;

        return $l?->isOk() ? ['label' => $l->data] : [];
    }

    private function order(string $reference): array
    {
        $r = $this->call('find', 'GET', 'getorders', ['query' => ['orderid' => $reference]]);
        $list = is_array($r->json('message')) ? $r->json('message') : [];

        return [$r, collect($list)->firstWhere('order_id', $reference)];
    }

    public function resolve(array $s, \DateTimeInterface $attemptedAt): Result
    {
        [$r, $o] = $this->order($s['reference']);
        if (! empty($o['tracking_number'])) {
            return Result::ok(['awbs' => [(string) $o['tracking_number']], 'provider_ref' => $s['reference']], $r->requestId);
        }
        if ($r->ok() && $r->json('message') === 'No order found' && now()->diffInMinutes($attemptedAt, true) >= 10) {
            return Result::refused('not_booked', 'Shipway has no order with this number.', $r->requestId);
        }

        return Result::unknown($o ? 'The order is in Shipway without an AWB. Give it a courier or cancel it there.' : 'Shipway has not confirmed this shipment yet.', $r->requestId);
    }

    public function pickup(array $p): Result
    {
        $groups = [];
        foreach ($p['shipments'] as $s) {
            $groups[$s['service_code'].'|'.($s['payment_method'] === 'cod' ? 'C' : 'P')][] = $s['ref'];
        }
        $done = 0;
        foreach ($groups as $k => $refs) {
            [$carrier, $pay] = explode('|', $k);
            $r = $this->call('pickup', 'POST', 'createpickup/', ['json' => ['pickup_date' => $p['date'], 'pickup_time' => $p['slot_start'] ?? '14:00', 'office_close_time' => $p['slot_end'] ?? '18:00', 'package_count' => (string) count($refs), 'carrier_id' => $carrier,
                'warehouse_id' => $p['location_id'], 'return_warehouse_id' => $p['location_id'], 'payment_type' => $pay, 'order_ids' => $refs]]);
            if (! $r->ok() || ! self::yes($r->json('success')) || self::yes($r->json('error'))) {
                $f = self::no($r, 'Shipway did not take the pickup request.');

                return $done ? Result::unknown("$done of ".count($groups).' pickup requests were taken, then: '.$f->message, $r->requestId) : $f;
            }
            $done++;
        }

        return Result::ok(['pickup_id' => $p['date']], $r->requestId ?? null);
    }

    public function cancel(string $awb, ?string $providerRef, bool $reverse = false): Result
    {
        $r = $this->call('cancel', 'POST', 'Cancel/', ['json' => ['awb_number' => [$awb]]]);
        $done = array_map('trim', explode(',', (string) $r->json('shipment_success_tracking_numbers', '')));

        return $r->ok() && in_array($awb, $done, true) ? Result::ok([], $r->requestId) : self::no($r, 'Shipway did not cancel this shipment.');
    }

    public function track(string $awb): Result
    {
        return $this->trackMany([$awb])[$awb];
    }

    public function trackMany(array $awbs): array
    {
        $out = [];
        foreach (array_chunk($awbs, 100) as $chunk) {
            $r = $this->call('track', 'GET', 'tracking', ['query' => ['awb_numbers' => implode(',', $chunk), 'tracking_history' => 1]]);
            $by = collect($r->ok() && is_array($r->json()) ? $r->json() : [])->keyBy(fn ($x) => (string) ($x['awb'] ?? ''));
            foreach ($chunk as $a) {
                $t = $by->get($a)['tracking_details'] ?? null;
                $out[$a] = ! $r->ok() ? $r->failure() : ($t ? Result::ok(['events' => self::events($t)], $r->requestId) : Result::refused('not_found', 'Shipway has no tracking for this AWB yet.', $r->requestId));
            }
        }

        return $out;
    }

    private static function events(array $t): array
    {
        $events = array_map(fn ($e) => ['status' => (string) ($e['status'] ?? ''), 'text' => (string) ($e['status'] ?? ''), 'code' => null, 'remarks' => $e['remarks'] ?? null, 'location' => $e['location'] ?? null, 'at' => self::ist($e['timestamp'] ?? null), 'canonical' => 'info'], $t['tracking_history'] ?? []);
        $events = array_values(array_filter($events, fn ($e) => $e['at']));
        // Only the short status code has a documented meaning, so it is what moves the shipment. Its time is the time of the newest scan.
        $code = strtoupper((string) ($t['shipment_status'] ?? ''));
        $d = $t['shipment_details'][0] ?? [];
        $at = $events ? max(array_column($events, 'at')) : self::ist($code === 'DEL' ? ($d['delivered_date'] ?? null) : ($d['pickup_date'] ?? null));
        if ($code !== '') {
            $events[] = ['status' => $code, 'text' => (string) ($d['current_status'] ?? $code), 'code' => $code, 'remarks' => null, 'location' => null, 'at' => $at ?? now()->utc()->toIso8601ZuluString(), 'canonical' => self::map($code)];
        }

        return $events;
    }

    public static function map(string $code): string
    {
        return match ($code) {
            'DEL' => 'delivered', 'INT' => 'in_transit', 'UND' => 'ndr', 'RTO' => 'rto_initiated', 'RTD' => 'rto_delivered', 'CAN' => 'cancelled', 'OOD', 'OFD' => 'out_for_delivery', 'RPKP' => 'picked_up', 'LOST' => 'lost', default => 'info',
        };
    }

    public function ndr(string $awb, string $action, array $data): Result
    {
        if (empty($data['ref'])) {
            return Result::refused('no_order', 'Shipway needs its order number for this. Do it in the Shipway panel.');
        }
        $base = ['order_id' => $data['ref'], 'order_tracking_number' => $awb, 'update_carrier' => '1'];
        $r = $action === 'return_to_origin'
            ? $this->call('ndr', 'POST', 'Ndr/RTO', ['json' => $base + ['date_time' => now('Asia/Kolkata')->format('Y-m-d H:i:s'), 'reason' => '5']])
            : $this->call('ndr', 'POST', 'Ndr/ReAttempt', ['json' => $base + array_filter(['date_time' => CarbonImmutable::parse($data['date'] ?? 'tomorrow', 'Asia/Kolkata')->setTime(10, 0)->format('Y-m-d H:i:s'), 'customer_notification' => '0',
                'address' => $data['address'] ?? null, 'phone' => isset($data['phone']) ? Phone::local($data['phone']) : null], fn ($v) => $v !== null)]);

        return $r->ok() && self::yes($r->json('success')) ? Result::ok(['pending' => true], $r->requestId) : self::no($r, 'Shipway did not take this request.');
    }

    /** Shipway documents no signature, so its messages cannot be trusted. Tracking is fetched instead. */
    public function verifyWebhook(array $headers, string $body, string $secret): bool
    {
        return false;
    }

    public static function webhookHelp(): string
    {
        return 'Not needed. Shipway does not sign its webhooks, so tracking is fetched every 30 minutes.';
    }
}
