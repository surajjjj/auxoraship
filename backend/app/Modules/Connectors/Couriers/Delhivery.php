<?php

namespace App\Modules\Connectors\Couriers;

use App\Modules\Connectors\CourierAdapter;
use App\Modules\Connectors\Result;
use App\Support\Phone;

/** Delhivery Express (B2C). Built from https://delhivery-express-api-doc.readme.io */
final class Delhivery extends CourierAdapter
{
    // Tracking allows 750 calls in 5 minutes and prices 40 a minute, for each IP address.
    protected const PER_MINUTE = 140;

    public static function code(): string
    {
        return 'delhivery';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'token', 'label' => 'API token', 'type' => 'password', 'required' => true, 'help' => 'From Delhivery One, or from your account manager. Staging and live have different tokens.'],
            ['key' => 'client_name', 'label' => 'Client name', 'type' => 'text', 'required' => true, 'help' => 'Exactly as registered with Delhivery, including capital letters.'],
        ];
    }

    public static function services(): array
    {
        return [
            ['code' => 'S', 'name' => 'Surface', 'mode' => 'surface', 'cod' => true, 'reverse' => true, 'multi' => true, 'max_weight_g' => 50000, 'divisor' => 5000],
            ['code' => 'E', 'name' => 'Express', 'mode' => 'air', 'cod' => true, 'reverse' => true, 'multi' => true, 'max_weight_g' => 30000, 'divisor' => 5000],
        ];
    }

    public static function needsWarehouse(): bool
    {
        return true;
    }

    private function url(string $path): string
    {
        return ($this->live() ? 'https://track.delhivery.com' : 'https://staging-express.delhivery.com').$path;
    }

    private function call(string $op, string $method, string $path, array $o = [])
    {
        return $this->http->call($op, $method, $this->url($path), $o + ['headers' => ['Authorization' => 'Token '.$this->credential('token')]]);
    }

    public function check(): Result
    {
        $r = $this->call('check', 'GET', '/c/api/pin-codes/json/', ['query' => ['filter_codes' => '110001']]);

        return $r->ok() && is_array($r->json('delivery_codes')) ? Result::ok([], $r->requestId) : $r->failure($r->ok() ? 'Delhivery answered, but not with a pincode list. Check the token.' : '');
    }

    public function serviceability(string $from, string $to, string $direction): Result
    {
        $r = $this->call('serviceability', 'GET', '/c/api/pin-codes/json/', ['query' => ['filter_codes' => "$from,$to"]]);
        if (! $r->ok()) {
            return $r->failure();
        }
        $pins = collect($r->json('delivery_codes', []))->pluck('postal_code')->keyBy('pin');
        $o = $pins->get($from) ?? $pins->get((int) $from);
        $d = $pins->get($to) ?? $pins->get((int) $to);
        $yes = fn ($x, $k) => strtoupper((string) ($x[$k] ?? '')) === 'Y';
        // A remark such as "Embargo" means the pincode is blocked for now.
        $clear = fn ($x) => $x && trim((string) ($x['remarks'] ?? '')) === '';
        $pickup = $clear($o) && $yes($o, 'pickup');

        return Result::ok(['pickup' => $pickup, 'prepaid' => $pickup && $clear($d) && $yes($d, 'pre_paid'), 'cod' => $pickup && $clear($d) && $yes($d, 'cod'),
            'serviceable' => $pickup && $clear($d) && ($yes($d, 'pre_paid') || $yes($d, 'cod'))], $r->requestId);
    }

    public function rates(array $q): Result
    {
        $s = $this->serviceability($q['from'], $q['to'], $q['direction']);
        if (! $s->isOk()) {
            return $s;
        }
        $fits = $q['direction'] === 'reverse' ? $s->data['serviceable'] : $s->data[$q['payment_method'] === 'cod' ? 'cod' : 'prepaid'];
        $quotes = [];
        foreach ($q['services'] as $code) {
            if (! $fits) {
                $quotes[] = ['service_code' => $code, 'status' => 'not_serviceable', 'error' => $q['payment_method'] === 'cod' && $s->data['prepaid'] ? 'COD is not available at this pincode.' : 'Delhivery does not serve this pincode pair.'];

                continue;
            }
            $r = $this->call('rates', 'GET', '/api/kinko/v1/invoice/charges/.json', ['query' => [
                'md' => $code, 'cgm' => $q['chargeable_g'][$code], 'o_pin' => $q['from'], 'd_pin' => $q['to'],
                'ss' => $q['direction'] === 'reverse' ? 'DTO' : 'Delivered', 'pt' => $q['payment_method'] === 'cod' ? 'COD' : 'Pre-paid', 'cod' => self::rupees($q['cod_minor']),
            ]]);
            $c = $r->json('0');
            if (! $r->ok() || ! isset($c['total_amount'])) {
                $quotes[] = ['service_code' => $code, 'status' => 'error', 'error' => $r->ok() ? 'Delhivery did not return a price.' : $r->failure()->message];

                continue;
            }
            $total = self::minor($c['total_amount']);
            $gross = self::minor($c['gross_amount'] ?? $c['total_amount']);
            $cod = self::minor($c['charge_COD'] ?? 0);
            $quotes[] = ['service_code' => $code, 'status' => 'quoted', 'freight_minor' => $gross - $cod, 'cod_minor' => $cod, 'surcharge_minor' => 0,
                'tax_minor' => $total - $gross, 'total_minor' => $total, 'chargeable_g' => (int) ($c['charged_weight'] ?? 0) ?: null, 'zone' => $c['zone'] ?? null];
        }

        return Result::ok(['quotes' => $quotes]);
    }

    public function registerWarehouse(array $w): Result
    {
        $name = $w['provider_name'];
        $r = $this->call('warehouse', 'POST', '/api/backend/clientwarehouse/create/', ['json' => [
            'name' => $name, 'registered_name' => $this->credential('client_name'), 'phone' => Phone::local($w['phone']), 'email' => $w['email'] ?? '',
            'address' => self::line($w), 'city' => $w['city'], 'pin' => $w['postal_code'], 'country' => 'India',
            'return_address' => self::line($w), 'return_pin' => $w['postal_code'], 'return_city' => $w['city'], 'return_state' => $w['state'], 'return_country' => 'India',
        ]]);
        $text = json_encode($r->json() ?? '');
        if (($r->ok() && $r->json('success')) || str_contains(strtolower($text), 'already exists')) {
            return Result::ok(['location_id' => $name], $r->requestId);
        }

        return $r->failure(is_string($r->json('error.0')) ? $r->json('error.0') : '');
    }

    public function book(array $s): Result
    {
        return $this->create($s, $s['payment_method'] === 'cod' ? 'COD' : 'Prepaid', $s['to']);
    }

    public function bookReturn(array $s): Result
    {
        // For a pickup, the "consignee" is the buyer the parcel is collected from.
        return $this->create($s, 'Pickup', $s['from']);
    }

    private function create(array $s, string $mode, array $party): Result
    {
        $n = count($s['packages']);
        $waybills = [];
        if ($n > 1) {
            $r = $this->call('waybills', 'GET', '/waybill/api/bulk/json/', ['query' => ['count' => $n]]);
            $waybills = array_values(array_filter(explode(',', trim((string) ($r->json() ?? $r->body), "\" \n"))));
            if (! $r->ok() || count($waybills) !== $n) {
                return Result::refused('no_waybills', 'Delhivery did not give waybills for the '.$n.' boxes. Nothing was booked.', $r->requestId);
            }
        }
        $boxes = [];
        foreach ($s['packages'] as $i => $p) {
            $boxes[] = array_filter([
                'waybill' => $waybills[$i] ?? null,
                'order' => $s['reference'], 'name' => $party['name'], 'add' => self::line($party), 'pin' => $party['postal_code'], 'city' => $party['city'],
                'state' => $party['state'], 'country' => 'India', 'phone' => [Phone::local($party['phone'])], 'payment_mode' => $mode,
                'cod_amount' => $mode === 'COD' ? (string) self::rupees($s['cod_minor']) : null, 'total_amount' => (string) self::rupees($s['value_minor']),
                'products_desc' => mb_substr(implode(', ', array_map(fn ($x) => $x['name'].' x '.$x['quantity'], $s['items'])), 0, 240),
                'hsn_code' => implode(',', array_unique(array_filter(array_column($s['items'], 'hsn')))), 'quantity' => (string) array_sum(array_column($s['items'], 'quantity')),
                'seller_name' => $s['return_to']['name'], 'seller_add' => self::line($s['return_to']), 'seller_inv' => $s['invoice_number'], 'seller_gst_tin' => $s['gstin'],
                'ewbn' => $s['eway_bill'], 'order_date' => $s['invoice_date'], 'weight' => (string) $p['weight_g'], 'shipping_mode' => $s['service_code'] === 'E' ? 'Express' : 'Surface',
                'shipment_length' => (string) round($p['length_mm'] / 10, 1), 'shipment_width' => (string) round($p['width_mm'] / 10, 1), 'shipment_height' => (string) round($p['height_mm'] / 10, 1),
                'return_name' => $s['return_to']['location_id'], 'return_add' => self::line($s['return_to']), 'return_pin' => $s['return_to']['postal_code'],
                'return_city' => $s['return_to']['city'], 'return_state' => $s['return_to']['state'], 'return_phone' => Phone::local($s['return_to']['phone']), 'return_country' => 'India',
            ] + ($n > 1 ? ['shipment_type' => 'MPS', 'mps_amount' => $mode === 'COD' ? (string) self::rupees($s['cod_minor']) : '0', 'mps_children' => (string) $n, 'master_id' => $waybills[0]] : []), fn ($v) => $v !== null && $v !== '');
        }
        $payload = ['shipments' => $boxes, 'pickup_location' => ['name' => $s['return_to']['location_id']]];
        $r = $this->call('book', 'POST', '/api/cmu/create.json', ['form' => ['format' => 'json', 'data' => json_encode($payload, JSON_UNESCAPED_UNICODE)]]);
        if (! $r->ok()) {
            return $r->failure();
        }
        $packages = $r->json('packages', []);
        $good = array_filter($packages, fn ($p) => ($p['status'] ?? '') === 'Success' && ! empty($p['waybill']));
        if ($packages && count($good) === $n) {
            return Result::ok(['awbs' => array_column($good, 'waybill'), 'provider_ref' => $r->json('upload_wbn')], $r->requestId);
        }
        if ($good) {
            return Result::unknown('Delhivery accepted only '.count($good).' of '.$n.' boxes. Check them in the Delhivery panel.', $r->requestId);
        }
        if (! is_array($r->json())) {
            return Result::unknown('Delhivery sent an answer that could not be read.', $r->requestId);
        }
        $why = collect($packages)->pluck('remarks')->flatten()->filter()->implode(' ') ?: (string) $r->json('rmk', 'Delhivery refused the booking without a reason.');

        return Result::refused('provider_refused', $why, $r->requestId);
    }

    public function resolve(array $s, \DateTimeInterface $attemptedAt): Result
    {
        $r = $this->call('find', 'GET', '/api/v1/packages/json/', ['query' => ['ref_ids' => $s['reference']]]);
        $list = array_column((array) $r->json('ShipmentData', []), 'Shipment');
        $list = array_values(array_filter($list, fn ($x) => ($x['ReferenceNo'] ?? '') === $s['reference'] && ! empty($x['AWB'])));
        if ($r->ok() && count($list) === count($s['packages'])) {
            return Result::ok(['awbs' => array_column($list, 'AWB')], $r->requestId);
        }
        // Delhivery answers 200 with an Error text when nothing matches. Wait ten minutes before trusting that.
        if ($r->ok() && ! $list && $r->json('Error') && now()->diffInMinutes($attemptedAt, true) >= 10) {
            return Result::refused('not_booked', 'Delhivery has no shipment with this number.', $r->requestId);
        }

        return Result::unknown('Delhivery has not confirmed this shipment yet.', $r->requestId);
    }

    public function label(string $awb, ?string $providerRef): Result
    {
        $r = $this->call('label', 'GET', '/api/p/packing_slip', ['query' => ['wbns' => $awb, 'pdf' => 'true', 'pdf_size' => '4R']]);
        $link = $r->json('packages.0.pdf_download_link');
        if (! $r->ok() || ! $link) {
            return $r->ok() ? Result::refused('no_label', 'Delhivery has no label for this AWB yet.', $r->requestId) : $r->failure();
        }

        return FileFetch::pdf($link, $r->requestId);
    }

    public function pickup(array $p): Result
    {
        $r = $this->call('pickup', 'POST', '/fm/request/new/', ['json' => ['pickup_time' => ($p['slot_start'] ?? '14:00').':00', 'pickup_date' => $p['date'],
            'pickup_location' => $p['location_id'], 'expected_package_count' => $p['packages']]]);

        return $r->ok() && $r->json('pickup_id') ? Result::ok(['pickup_id' => (string) $r->json('pickup_id')], $r->requestId) : $r->failure($r->ok() ? 'Delhivery did not return a pickup number.' : '');
    }

    public function cancel(string $awb, ?string $providerRef, bool $reverse = false): Result
    {
        $r = $this->call('cancel', 'POST', '/api/p/edit', ['json' => ['waybill' => $awb, 'cancellation' => 'true']]);
        $yes = $r->json('status') === true || strtolower((string) $r->json('status')) === 'true';

        return $r->ok() && $yes ? Result::ok([], $r->requestId) : ($r->ok() ? Result::refused('cancel_refused', (string) ($r->json('remark') ?: $r->json('error') ?: 'Delhivery did not cancel this shipment.'), $r->requestId) : $r->failure());
    }

    public function track(string $awb): Result
    {
        return $this->trackMany([$awb])[$awb];
    }

    public function trackMany(array $awbs): array
    {
        $out = [];
        foreach (array_chunk($awbs, 50) as $chunk) {
            $r = $this->call('track', 'GET', '/api/v1/packages/json/', ['query' => ['waybill' => implode(',', $chunk)]]);
            $found = collect($r->ok() ? $r->json('ShipmentData', []) : [])->pluck('Shipment')->keyBy('AWB');
            foreach ($chunk as $a) {
                $s = $found->get($a);
                $out[$a] = ! $r->ok() ? $r->failure() : ($s ? Result::ok(['events' => self::events($s), 'promised_on' => substr((string) ($s['ExpectedDeliveryDate'] ?? ''), 0, 10) ?: null], $r->requestId)
                    : Result::refused('not_found', 'Delhivery has no tracking for this AWB yet.', $r->requestId));
            }
        }

        return $out;
    }

    private static function events(array $s): array
    {
        $events = [];
        foreach ($s['Scans'] ?? [] as $x) {
            $d = $x['ScanDetail'] ?? $x;
            $events[] = self::event($d['Scan'] ?? '', $d['ScanType'] ?? '', $d['StatusCode'] ?? null, $d['Instructions'] ?? null, $d['ScannedLocation'] ?? null, $d['StatusDateTime'] ?? $d['ScanDateTime'] ?? null);
        }
        $c = $s['Status'] ?? [];
        if ($c) {
            $events[] = self::event($c['Status'] ?? '', $c['StatusType'] ?? '', $c['StatusCode'] ?? $s['NSLCode'] ?? null, $c['Instructions'] ?? null, $c['StatusLocation'] ?? null, $c['StatusDateTime'] ?? null);
        }

        return array_values(array_filter($events, fn ($e) => $e['at']));
    }

    private static function event(string $status, string $type, ?string $code, ?string $remarks, ?string $place, ?string $at): array
    {
        return ['status' => trim("$type $status"), 'text' => $status, 'code' => $code, 'remarks' => $remarks, 'location' => $place, 'at' => self::ist($at), 'canonical' => self::map($status, $type, $code)];
    }

    public static function map(string $status, string $type, ?string $code): string
    {
        $s = strtolower($status);
        // Status codes that the NDR API accepts are failed delivery attempts.
        $failed = in_array($code, ['EOD-74', 'EOD-15', 'EOD-104', 'EOD-43', 'EOD-86', 'EOD-11', 'EOD-16', 'EOD-69', 'EOD-6', 'EOD-3'], true);

        return match (true) {
            $type === 'DL' && $s === 'rto' => 'rto_delivered',
            $type === 'DL' => 'delivered',
            $type === 'RT' => 'rto_in_transit',
            $type === 'CN' || $s === 'canceled' || $s === 'cancelled' => 'cancelled',
            $s === 'lost' => 'lost',
            $type === 'PP' || in_array($s, ['manifested', 'not picked', 'open', 'scheduled'], true) => 'info',
            $type === 'UD' && $s === 'dispatched' => 'out_for_delivery',
            $type === 'UD' && $s === 'pending' && $failed => 'ndr',
            in_array($s, ['in transit', 'pending', 'dispatched', 'picked up'], true) => 'in_transit',
            default => 'info',
        };
    }

    public function ndr(string $awb, string $action, array $data): Result
    {
        $item = match ($action) {
            'reattempt' => ['waybill' => $awb, 'act' => 'RE-ATTEMPT'],
            'reschedule' => ['waybill' => $awb, 'act' => 'DEFER_DLV', 'action_data' => ['deferred_date' => $data['date']]],
            'update_address', 'update_phone' => ['waybill' => $awb, 'act' => 'EDIT_DETAILS', 'action_data' => array_filter(['add' => $data['address'] ?? null, 'phone' => isset($data['phone']) ? Phone::local($data['phone']) : null, 'name' => $data['name'] ?? null])],
            default => null,
        };
        if (! $item) {
            return Result::unavailable('Delhivery does not document this action. Ask for the return in Delhivery One, or cancel the shipment to turn it back.');
        }
        $r = $this->call('ndr', 'POST', '/api/p/update', ['json' => ['data' => [$item]]]);

        return $r->ok() && $r->json('request_id') ? Result::ok(['reference' => $r->json('request_id'), 'pending' => true], $r->requestId) : $r->failure($r->ok() ? 'Delhivery did not confirm the request.' : '');
    }

    public function parseWebhook(array $body): array
    {
        $s = $body['Shipment'] ?? null;
        if (! $s || empty($s['AWB']) || empty($s['Status'])) {
            return parent::parseWebhook($body);
        }

        return [(string) $s['AWB'] => self::events($s)];
    }

    public static function webhookHelp(): string
    {
        return 'Ask Delhivery to send scan updates to this URL, with the secret in the Authorization header. Delhivery needs 5 to 6 working days. Until then, tracking is fetched every 30 minutes.';
    }
}
