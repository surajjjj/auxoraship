<?php

namespace App\Modules\Connectors\Couriers;

use App\Modules\Connectors\CourierAdapter;
use App\Modules\Connectors\LoginFailed;
use App\Modules\Connectors\Result;
use App\Support\Phone;
use Carbon\CarbonImmutable;

/**
 * Ekart Elite. Built from the official document at https://app.elite.ekartlogistics.in/api/docs
 */
final class Ekart extends CourierAdapter
{
    private const BASE = 'https://app.elite.ekartlogistics.in';

    public static function code(): string
    {
        return 'ekart';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'client_id', 'label' => 'Client ID', 'type' => 'text', 'required' => true, 'help' => 'Ekart Elite panel, under Settings, API.'],
            ['key' => 'username', 'label' => 'API user name', 'type' => 'text', 'required' => true],
            ['key' => 'password', 'label' => 'API password', 'type' => 'password', 'required' => true],
        ];
    }

    public static function services(): array
    {
        return [
            ['code' => 'SURFACE', 'name' => 'Surface', 'mode' => 'surface', 'cod' => true, 'reverse' => true, 'multi' => false, 'max_weight_g' => null, 'divisor' => 5000],
            ['code' => 'EXPRESS', 'name' => 'Express', 'mode' => 'air', 'cod' => true, 'reverse' => true, 'multi' => false, 'max_weight_g' => null, 'divisor' => 5000],
        ];
    }

    public static function needsWarehouse(): bool
    {
        return true;
    }

    private function call(string $op, string $method, string $path, array $o = [])
    {
        if (! $this->live()) {
            throw new LoginFailed('Ekart Elite has no known test address. Connect a live account.');
        }
        $token = $this->token(function () {
            $r = $this->http->call('login', 'POST', self::BASE.'/integrations/v2/auth/token/'.rawurlencode($this->credential('client_id')), ['secret' => true, 'json' => ['username' => $this->credential('username'), 'password' => $this->credential('password')]]);
            if (! $r->ok() || ! $r->json('access_token')) {
                throw new LoginFailed('Ekart did not accept the login: '.($r->json('description') ?? $r->json('message') ?? $r->error ?? 'error '.$r->status), in_array($r->status, [400, 401, 403], true));
            }

            return [$r->json('access_token'), (int) $r->json('expires_in', 300)];
        });

        return $this->http->call($op, $method, self::BASE.$path, $o + ['headers' => ['Authorization' => 'Bearer '.$token]]);
    }

    public function check(): Result
    {
        $r = $this->call('check', 'GET', '/api/v2/addresses');

        return $r->ok() ? Result::ok([], $r->requestId) : $r->failure();
    }

    public function serviceability(string $from, string $to, string $direction): Result
    {
        $r = $this->call('serviceability', 'GET', '/api/v2/serviceability/'.$to);
        if (! $r->ok()) {
            return $r->failure();
        }
        $d = $r->json('details', []);

        return Result::ok(['serviceable' => (bool) $r->json('status'), 'prepaid' => (bool) ($d['forward_drop'] ?? false), 'cod' => ($d['forward_drop'] ?? false) && ($d['cod'] ?? false), 'reverse' => (bool) ($d['reverse_pickup'] ?? false)], $r->requestId);
    }

    public function rates(array $q): Result
    {
        $out = [];
        $last = null;
        foreach ($q['services'] as $code) {
            $last = $this->rate($q, $code);
            $out[] = $last->data['quote'] ?? ['service_code' => $code, 'status' => 'error', 'error' => $last->message];
        }

        return $last && ! array_filter($out, fn ($x) => $x['status'] !== 'error') ? $last : Result::ok(['quotes' => $out]);
    }

    private function rate(array $q, string $code): Result
    {
        $p = $q['packages'][0];
        $r = $this->call('rates', 'POST', '/data/v3/serviceability', ['json' => array_filter([
            'pickupPincode' => $q['from'], 'dropPincode' => $q['to'], 'length' => (string) ceil($p['length_mm'] / 10), 'height' => (string) ceil($p['height_mm'] / 10), 'width' => (string) ceil($p['width_mm'] / 10),
            'weight' => (string) array_sum(array_column($q['packages'], 'weight_g')), 'paymentType' => $q['payment_method'] === 'cod' ? 'COD' : 'Prepaid', 'serviceType' => $code,
            'codAmount' => $q['payment_method'] === 'cod' ? (string) self::rupees($q['cod_minor']) : null, 'invoiceAmount' => (string) self::rupees($q['value_minor'])], fn ($v) => $v !== null)]);
        if (! $r->ok()) {
            return $r->failure();
        }
        $x = $r->json('0');
        $rev = $q['direction'] === 'reverse';
        $c = $x[$rev ? 'reverseDeliveredCharges' : 'forwardDeliveredCharges'] ?? null;
        if (! $c) {
            return Result::ok(['quote' => ['service_code' => $code, 'status' => 'not_serviceable', 'error' => 'Ekart does not serve this pincode pair with this service.']]);
        }

        return Result::ok(['quote' => ['service_code' => $code, 'status' => 'quoted', 'freight_minor' => self::minor($c[$rev ? 'reverseFreight' : 'forwardFreight']), 'surcharge_minor' => self::minor($c[$rev ? 'reverseFuelSurcharge' : 'forwardFuelSurcharge']),
            'cod_minor' => self::minor($c['codCharges'] ?? 0), 'tax_minor' => self::minor($c[$rev ? 'reverseTotalTax' : 'deliveredTotalTax']), 'total_minor' => self::minor($c[$rev ? 'totalReverseDeliveredCharges' : 'totalForwardDeliveredEstimate']),
            'eta_days' => $x['tat']['max'] ?? null]]);
    }

    public function registerWarehouse(array $w): Result
    {
        $r = $this->call('warehouse', 'POST', '/api/v2/address', ['json' => ['alias' => $w['provider_name'], 'phone' => (int) Phone::local($w['phone']), 'address_line1' => $w['line1'], 'address_line2' => (string) ($w['line2'] ?? ''),
            'pincode' => (int) $w['postal_code'], 'city' => $w['city'], 'state' => $w['state'], 'country' => 'India']]);

        return $r->ok() && $r->json('status') ? Result::ok(['location_id' => $r->json('alias', $w['provider_name'])], $r->requestId) : $r->failure((string) $r->json('remark', ''));
    }

    public function book(array $s): Result
    {
        return $this->create($s, $s['payment_method'] === 'cod' ? 'COD' : 'Prepaid');
    }

    public function bookReturn(array $s): Result
    {
        return $this->create($s, 'Pickup');
    }

    private function create(array $s, string $mode): Result
    {
        if (count($s['packages']) > 1) {
            return Result::refused('single_box_only', 'Multi-box booking with Ekart is not built. Make one shipment for each box.');
        }
        $p = $s['packages'][0];
        // For a return, Ekart wants the addresses the same way as for a delivery: the customer is the drop and the seller is the pickup.
        [$seller, $customer] = $mode === 'Pickup' ? [$s['to'], $s['from']] : [$s['from'], $s['to']];
        $loc = fn (array $a) => ['location_type' => 'Office', 'address' => self::line($a), 'city' => $a['city'], 'state' => $a['state'], 'country' => 'India', 'name' => $a['location_id'] ?? $a['name'], 'phone' => (int) Phone::local($a['phone']), 'pin' => (int) $a['postal_code']];
        $taxable = self::rupees($s['value_minor'] - $s['tax_minor']);
        $r = $this->call('book', 'PUT', '/api/v1/package/create', ['json' => array_filter([
            'seller_name' => $s['return_to']['name'], 'seller_address' => self::line($s['return_to']), 'seller_gst_tin' => (string) $s['gstin'], 'order_number' => $s['reference'],
            'invoice_number' => $s['invoice_number'], 'invoice_date' => $s['invoice_date'], 'consignee_name' => $customer['name'], 'consignee_alternate_phone' => Phone::local($customer['phone']),
            'products_desc' => mb_substr(implode(', ', array_column($s['items'], 'name')), 0, 200), 'payment_mode' => $mode, 'service' => $s['service_code'], 'category_of_goods' => 'General', 'hsn_code' => $s['items'][0]['hsn'] ?? null,
            'total_amount' => self::rupees($s['value_minor']), 'tax_value' => self::rupees($s['tax_minor']), 'taxable_amount' => $taxable, 'commodity_value' => (string) $taxable, 'quantity' => array_sum(array_column($s['items'], 'quantity')),
            'weight' => $p['weight_g'], 'length' => (int) ceil($p['length_mm'] / 10), 'width' => (int) ceil($p['width_mm'] / 10), 'height' => (int) ceil($p['height_mm'] / 10),
            'return_reason' => $mode === 'Pickup' ? ($s['items'][0]['reason'] ?? 'Customer return') : '', 'ewbn' => $s['eway_bill'],
            'drop_location' => $loc($customer), 'pickup_location' => $loc($seller), 'return_location' => $loc($s['return_to']),
        ], fn ($v) => $v !== null) + ['cod_amount' => $mode === 'COD' ? self::rupees($s['cod_minor']) : 0, 'consignee_gst_amount' => 0]]);
        if (! $r->ok()) {
            return $r->failure();
        }
        if ($r->json('status') === true && $r->json('tracking_id')) {
            return Result::ok(['awbs' => [(string) $r->json('tracking_id')], 'provider_ref' => $r->json('vendor')], $r->requestId);
        }

        return $r->json('status') === false ? Result::refused('provider_refused', (string) $r->json('remark', 'Ekart refused the booking.'), $r->requestId) : Result::unknown('Ekart sent an answer that could not be read.', $r->requestId);
    }

    public function label(string $awb, ?string $providerRef): Result
    {
        $r = $this->call('label', 'POST', '/api/v1/package/label', ['query' => ['json_only' => 'false'], 'json' => ['ids' => [$awb]]]);

        return $r->ok() ? FileFetch::accept($r->body, $r->requestId) : $r->failure();
    }

    public function manifest(array $awbs): Result
    {
        $r = $this->call('manifest', 'POST', '/data/v2/generate/manifest', ['json' => ['ids' => array_slice($awbs, 0, 100)]]);

        return $r->ok() && $r->json('manifestDownloadUrl') ? FileFetch::pdf($r->json('manifestDownloadUrl'), $r->requestId) : $r->failure();
    }

    public function cancel(string $awb, ?string $providerRef, bool $reverse = false): Result
    {
        $r = $this->call('cancel', 'DELETE', '/api/v1/package/cancel', ['query' => ['tracking_id' => $awb]]);
        $one = $r->json('data.0', $r->json());

        return $r->ok() && ($one['status'] ?? false) === true ? Result::ok([], $r->requestId) : ($r->ok() ? Result::refused('cancel_refused', (string) ($one['remark'] ?? 'Ekart did not cancel this shipment.'), $r->requestId) : $r->failure());
    }

    public function track(string $awb): Result
    {
        $r = $this->http->call('track', 'GET', self::BASE.'/api/v1/track/'.rawurlencode($awb));
        if (! $r->ok()) {
            return $r->failure();
        }
        $t = $r->json('track', []);
        $all = $t['details'] ?? [];
        $all[] = $t;
        $at = fn ($ms) => $ms ? CarbonImmutable::createFromTimestampMsUTC((int) $ms) : null;

        return Result::ok(['promised_on' => $at($r->json('edd'))?->setTimezone('Asia/Kolkata')->toDateString(), 'events' => array_values(array_filter(array_map(fn ($e) => [
            'status' => (string) ($e['status'] ?? ''), 'text' => (string) ($e['status'] ?? ''), 'code' => null, 'remarks' => $e['desc'] ?? null, 'location' => $e['location'] ?? null,
            'at' => $at($e['ctime'] ?? null)?->toIso8601ZuluString(), 'canonical' => self::map((string) ($e['status'] ?? ''))], $all), fn ($e) => $e['at']))], $r->requestId);
    }

    public static function map(string $status): string
    {
        return match ($status) {
            'Picked Up' => 'picked_up', 'In Transit', 'Shipment Delayed' => 'in_transit', 'Out for Delivery' => 'out_for_delivery', 'Delivered' => 'delivered', 'Undelivered' => 'ndr',
            'Cancelled', 'Seller Cancelled', 'Pickup Cancelled' => 'cancelled', 'RTO Requested', 'Seller RTO Requested' => 'rto_initiated', 'RTO In Transit', 'RTO Out for Delivery', 'RTO Failed', 'RTO Shipment Delayed' => 'rto_in_transit',
            'RTO Delivered' => 'rto_delivered', 'Lost' => 'lost', 'Damaged' => 'damaged', default => 'info',
        };
    }

    public function ndr(string $awb, string $action, array $data): Result
    {
        $body = match ($action) {
            'return_to_origin' => ['action' => 'RTO', 'wbn' => $awb],
            'reattempt', 'reschedule', 'update_address', 'update_phone' => array_filter(['action' => 'Re-Attempt', 'wbn' => $awb, 'phone' => isset($data['phone']) ? Phone::local($data['phone']) : null, 'address' => $data['address'] ?? null, 'instructions' => $data['note'] ?? null,
                'date' => CarbonImmutable::parse($data['date'] ?? 'tomorrow', 'Asia/Kolkata')->getTimestampMs()]),
            default => null,
        };
        $r = $this->call('ndr', 'POST', '/api/v2/package/ndr', ['json' => $body]);

        return $r->ok() && $r->json('status') === true ? Result::ok([], $r->requestId) : $r->failure((string) $r->json('remark', ''));
    }

    public static function webhookVerification(): string
    {
        return 'hmac_sha256';
    }

    public function verifyWebhook(array $headers, string $body, string $secret): bool
    {
        // The header name is not public. Any header that carries the right HMAC of the body proves the sender knows the secret.
        $raw = hash_hmac('sha256', $body, $secret, true);
        foreach ($headers as $values) {
            foreach ((array) $values as $v) {
                $v = preg_replace('/^sha256=/', '', (string) $v);
                if (hash_equals(bin2hex($raw), strtolower($v)) || hash_equals(base64_encode($raw), $v)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function webhookHelp(): string
    {
        return 'In Ekart Elite, add a webhook with this URL and secret for the topic track_updated.';
    }
}
