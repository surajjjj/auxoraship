<?php

namespace App\Modules\Connectors\Couriers;

use App\Modules\Connectors\CourierAdapter;
use App\Modules\Connectors\Result;
use App\Support\Phone;

/** Shadowfax forward and reverse logistics. Built from https://developer.shadowfax.in */
final class Shadowfax extends CourierAdapter
{
    public static function code(): string
    {
        return 'shadowfax';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'token', 'label' => 'API token', 'type' => 'password', 'required' => true, 'help' => 'Shadowfax 360, under Resources.'],
            ['key' => 'pickup_type', 'label' => 'Pickup from', 'type' => 'select', 'options' => ['warehouse' => 'My warehouse', 'seller' => 'Seller address'], 'required' => true, 'help' => 'Must match your Shadowfax contract.'],
        ];
    }

    public static function services(): array
    {
        return [
            ['code' => 'Regular', 'name' => 'Regular', 'mode' => 'air', 'cod' => true, 'reverse' => true, 'multi' => false, 'max_weight_g' => null, 'divisor' => 5000],
            ['code' => 'Surface', 'name' => 'Surface', 'mode' => 'surface', 'cod' => true, 'reverse' => false, 'multi' => false, 'max_weight_g' => null, 'divisor' => 5000],
        ];
    }

    private function call(string $op, string $method, string $path, array $o = [])
    {
        $base = $this->live() ? 'https://dale.shadowfax.in/api' : 'https://dale.staging.shadowfax.in/api';

        return $this->http->call($op, $method, $base.$path, $o + ['headers' => ['Authorization' => 'Token '.$this->credential('token')]]);
    }

    public function check(): Result
    {
        $r = $this->call('check', 'GET', '/v1/clients/serviceability/', ['query' => ['service' => 'customer_delivery', 'pincodes' => '560007']]);

        return $r->ok() && is_array($r->json()) ? Result::ok([], $r->requestId) : $r->failure();
    }

    public function serviceability(string $from, string $to, string $direction): Result
    {
        $type = $this->credential('pickup_type') === 'seller' ? 'seller_pickup' : 'warehouse_pickup';
        $a = $this->call('serviceability', 'GET', '/v1/clients/serviceability/', ['query' => ['service' => 'customer_delivery', 'pincodes' => $to]]);
        if (! $a->ok()) {
            return $a->failure();
        }
        $b = $this->call('serviceability', 'GET', '/v1/clients/serviceability/', ['query' => ['service' => $type, 'pincodes' => $from]]);
        if (! $b->ok()) {
            return $b->failure();
        }
        $services = collect($a->json())->firstWhere('code', (int) $to)['services'] ?? [];
        $pickup = (bool) collect($b->json())->firstWhere('code', (int) $from);

        // The page lists no separate COD flag, so COD follows delivery.
        return Result::ok(['pickup' => $pickup, 'services' => $services, 'serviceable' => $pickup && $services, 'prepaid' => $pickup && $services, 'cod' => $pickup && $services], $b->requestId);
    }

    public function rates(array $q): Result
    {
        $s = $this->serviceability($q['from'], $q['to'], $q['direction']);
        if (! $s->isOk()) {
            return $s;
        }
        $quotes = [];
        foreach ($q['services'] as $code) {
            if ($q['direction'] === 'forward' && (! $s->data['pickup'] || ! in_array($code, $s->data['services'], true))) {
                $quotes[] = ['service_code' => $code, 'status' => 'not_serviceable', 'error' => 'Shadowfax does not offer this service for this pincode pair.'];

                continue;
            }
            $r = $this->call('rates', 'POST', '/v1/clients/rate_calculator/', ['json' => ['origin_pincode' => (int) $q['from'], 'destination_pincode' => (int) $q['to'],
                'service' => $q['direction'] === 'reverse' ? 'reverse' : 'forward', 'weight' => round($q['chargeable_g'][$code] / 1000, 3)]]);
            if (! $r->ok() || $r->json('shipping_rate') === null) {
                $quotes[] = ['service_code' => $code, 'status' => 'error', 'error' => $r->ok() ? (string) $r->json('message') : $r->failure()->message.' (Shadowfax gives prices by API to prepaid clients only.)'];

                continue;
            }
            $freight = self::minor($r->json('shipping_rate'));
            $tax = self::minor($r->json('gst'));
            $quotes[] = ['service_code' => $code, 'status' => 'quoted', 'freight_minor' => $freight, 'cod_minor' => 0, 'surcharge_minor' => 0, 'tax_minor' => $tax, 'total_minor' => $freight + $tax, 'zone' => $r->json('zone')];
        }

        return Result::ok(['quotes' => $quotes]);
    }

    public function book(array $s): Result
    {
        if (count($s['packages']) > 1) {
            return Result::refused('single_box_only', 'Multi-box booking with Shadowfax is not built. Make one shipment for each box.');
        }
        $type = $this->credential('pickup_type') ?: 'warehouse';
        $f = $s['from'];
        $b = $s['return_to'];
        $p = $s['packages'][0];
        $r = $this->call('book', 'POST', '/v3/clients/orders/', ['json' => [
            'order_details' => array_filter(['client_order_id' => $s['reference'], 'product_value' => self::rupees($s['value_minor']), 'payment_mode' => $s['payment_method'] === 'cod' ? 'cod' : 'prepaid',
                'actual_weight' => $p['weight_g'], 'volumetric_weight' => (int) ceil($p['length_mm'] * $p['width_mm'] * $p['height_mm'] / 5000), 'eway_bill' => $s['eway_bill'], 'gstin_number' => $s['gstin'], 'order_service' => $s['service_code']], fn ($v) => $v !== null && $v !== '')
                + ['cod_amount' => $s['payment_method'] === 'cod' ? self::rupees($s['cod_minor']) : 0],
            'customer_details' => ['name' => $s['to']['name'], 'contact' => Phone::local($s['to']['phone']), 'address_line_1' => self::line($s['to']), 'city' => $s['to']['city'], 'pincode' => (int) $s['to']['postal_code'], 'state' => $s['to']['state']],
            'pickup_details' => ['pickup_type' => $type, 'name' => $f['name'], 'contact' => Phone::local($f['phone']), 'address_line_1' => self::line($f), 'city' => $f['city'], 'pincode' => (int) $f['postal_code']],
            'return_details' => ['return_type' => $type === 'seller' ? 'seller' : 'origin', 'name' => $b['name'], 'contact' => Phone::local($b['phone']), 'address_line_1' => self::line($b), 'city' => $b['city'], 'pincode' => (int) $b['postal_code']],
            'product_details' => array_map(fn ($i) => array_filter(['sku_name' => $i['name'], 'sku_id' => $i['sku'], 'price' => self::rupees($i['price_minor']), 'hsn_code' => $i['hsn'], 'invoice_no' => $s['invoice_number']], fn ($v) => $v !== null), $s['items']),
        ]]);
        if (! $r->ok()) {
            return $r->failure();
        }
        if ($r->json('message') === 'Success' && $r->json('data.awb_number')) {
            return Result::ok(['awbs' => [$r->json('data.awb_number')], 'provider_ref' => (string) $r->json('data.id'), 'promised_on' => substr((string) $r->json('data.promised_delivery_date'), 0, 10) ?: null], $r->requestId);
        }
        // The same number sent again within five minutes returns the shipment that already exists.
        if ($r->json('AWB') && $r->json('COID') === $s['reference']) {
            return Result::ok(['awbs' => [$r->json('AWB')]], $r->requestId);
        }
        if ($r->json('message') === null) {
            return Result::unknown('Shadowfax sent an answer that could not be read.', $r->requestId);
        }

        return Result::refused('provider_refused', is_string($r->json('errors')) ? $r->json('errors') : (json_encode($r->json('errors')) ?: 'Shadowfax refused the booking.'), $r->requestId);
    }

    public function resolve(array $s, \DateTimeInterface $attemptedAt): Result
    {
        // Within five minutes Shadowfax treats the same order number as the same order, so asking again is safe. Later it is not.
        if (now()->diffInSeconds($attemptedAt, true) < 240) {
            return $this->book($s);
        }

        return Result::unavailable('More than five minutes have passed, so asking Shadowfax again could book twice. Look for this number in Shadowfax 360.');
    }

    public function bookReturn(array $s): Result
    {
        $f = $s['from'];
        $b = $s['to'];
        $r = $this->call('book_return', 'POST', '/v1/clients/pickup/orders/', ['json' => [
            'order_details' => ['client_order_id' => $s['reference'], 'price' => self::rupees($s['value_minor']), 'total_amount' => self::rupees($s['value_minor'])],
            'customer_details' => ['name' => $f['name'], 'contact' => Phone::local($f['phone']), 'address' => self::line($f), 'city' => $f['city'], 'pincode' => (int) $f['postal_code'], 'alternate_contact' => ''],
            'return_details' => ['return_type' => $this->credential('pickup_type') ?: 'warehouse', 'name' => $b['name'], 'contact' => Phone::local($b['phone']), 'address' => self::line($b), 'city' => $b['city'], 'pincode' => (int) $b['postal_code']],
            'sku_details' => array_map(fn ($i) => ['sku_id' => $i['sku'], 'sku_name' => $i['name'], 'price' => self::rupees($i['price_minor']), 'return_reason' => $i['reason'] ?? 'Customer return', 'qc_required' => false, 'hsn_code' => (string) $i['hsn']], $s['items']),
        ]]);
        if (! $r->ok()) {
            return $r->failure();
        }

        return $r->json('message') === 'Success' && $r->json('data.awb_number')
            ? Result::ok(['awbs' => [$r->json('data.awb_number')]], $r->requestId)
            : Result::refused('provider_refused', json_encode($r->json('errors') ?? $r->json('message')) ?: 'Shadowfax refused the return.', $r->requestId);
    }

    public function label(string $awb, ?string $providerRef): Result
    {
        $r = $this->call('label', 'POST', '/client/generate_label/', ['json' => ['awb_number' => $awb, 'file_type' => 'pdf']]);

        return $r->ok() && $r->json('data.label_url') ? FileFetch::pdf($r->json('data.label_url'), $r->requestId) : $r->failure($r->ok() ? 'Shadowfax did not return a label.' : '');
    }

    public function cancel(string $awb, ?string $providerRef, bool $reverse = false): Result
    {
        $r = $this->call('cancel', 'POST', $reverse ? '/v2/clients/requests/mark_cancel' : '/v3/clients/orders/cancel/', ['json' => ['request_id' => $awb, 'cancel_remarks' => 'Cancelled by seller']]);

        return $r->ok() && (int) $r->json('responseCode') === 200 ? Result::ok([], $r->requestId)
            : ($r->ok() ? Result::refused('cancel_refused', (string) $r->json('responseMsg', 'Shadowfax did not cancel this shipment.'), $r->requestId) : $r->failure());
    }

    public function track(string $awb): Result
    {
        return $this->trackMany([$awb])[$awb];
    }

    public function trackMany(array $awbs): array
    {
        $out = [];
        foreach (array_chunk($awbs, 50) as $chunk) {
            $r = $this->call('track', 'POST', '/v4/clients/bulk_track/', ['json' => ['awb_numbers' => $chunk]]);
            $found = collect($r->ok() ? $r->json('data', []) : [])->keyBy('awb_number');
            foreach ($chunk as $a) {
                $o = $found->get($a);
                $out[$a] = ! $r->ok() ? $r->failure() : ($o ? Result::ok(['promised_on' => substr((string) ($o['promised_delivery_date'] ?? ''), 0, 10) ?: null,
                    'events' => array_map(fn ($e) => ['status' => $e['status_id'], 'text' => $e['status'] ?? $e['status_id'], 'code' => $e['status_id'], 'remarks' => $e['remarks'] ?? null, 'location' => $e['location'] ?? null,
                        'at' => self::ist($e['created'] ?? null), 'canonical' => self::map((string) $e['status_id'])], $o['tracking_details'] ?? [])], $r->requestId)
                    : Result::refused('not_found', 'Shadowfax has no tracking for this AWB.', $r->requestId));
            }
        }

        return $out;
    }

    public static function map(string $id): string
    {
        return match ($id) {
            'picked', 'received_from_client_warehouse' => 'picked_up',
            'recd_at_rev_hub', 'recd_at_fwd_hub', 'recd_at_fwd_dc', 'assigned_for_delivery', 'pincode_updated', 'reopen_ndr', 'pending_inscan', 'ewb_on_hold' => 'in_transit',
            'ofd' => 'out_for_delivery', 'delivered', 'partially_delivered' => 'delivered',
            'cid', 'nc', 'na', 'on_hold' => 'ndr', 'cancelled_by_customer' => 'cancelled',
            'rts', 'rto' => 'rto_initiated', 'rts_in_process', 'rts_nd', 'rto_nd' => 'rto_in_transit', 'rts_d', 'rto_d' => 'rto_delivered', 'lost' => 'lost',
            default => 'info',
        };
    }

    public function ndr(string $awb, string $action, array $data): Result
    {
        $body = ['awb_number' => $awb];
        $d = array_filter(['contact' => isset($data['phone']) ? Phone::local($data['phone']) : null, 'address_line_1' => $data['address'] ?? null]);
        if ($d) {
            $body['delivery_details'] = $d;
        }
        $body['status_update'] = match ($action) {
            'reattempt', 'update_address', 'update_phone' => ['status' => 'reopen_ndr'],
            'return_to_origin' => ['status' => $this->credential('pickup_type') === 'seller' ? 'rts' : 'rto'],
            default => null,
        };
        if (! $body['status_update']) {
            return Result::unavailable('Shadowfax does not document a delivery date change. Ask for a new attempt instead.');
        }
        $r = $this->call('ndr', 'POST', '/v3/clients/order_update/', ['json' => $body]);

        return $r->ok() && str_contains(strtolower((string) $r->json('message')), 'accepted') ? Result::ok([], $r->requestId) : $r->failure($r->ok() ? (string) $r->json('message', 'Shadowfax did not accept the action.') : '');
    }

    public static function webhookHelp(): string
    {
        return 'Add this URL as the callback in Shadowfax 360, or give it to your account manager. Each call only tells us which AWB changed; the status is then read from the Shadowfax tracking API.';
    }
}
