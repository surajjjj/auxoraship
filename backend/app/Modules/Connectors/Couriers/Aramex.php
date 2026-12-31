<?php

namespace App\Modules\Connectors\Couriers;

use App\Modules\Connectors\CourierAdapter;
use App\Modules\Connectors\Result;
use Carbon\CarbonImmutable;

/**
 * Aramex for parcels from India to other countries. Built from the Shipping Services API manual and the Shipments Tracking API manual,
 * https://www.aramex.com/docs/default-source/resourses/resourcesdata/shipping-services-api-manual.pdf
 * The tracking manual has no list of update codes, so only updates whose words are clear move a shipment.
 */
final class Aramex extends CourierAdapter
{
    use Abroad;

    public static function code(): string
    {
        return 'aramex';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'username', 'label' => 'User name (email)', 'type' => 'text', 'required' => true],
            ['key' => 'password', 'label' => 'Password', 'type' => 'password', 'required' => true],
            ['key' => 'account_number', 'label' => 'Account number', 'type' => 'text', 'required' => true],
            ['key' => 'account_pin', 'label' => 'Account PIN', 'type' => 'password', 'required' => true],
            ['key' => 'account_entity', 'label' => 'Account entity', 'type' => 'text', 'required' => true, 'help' => 'Three letters of your Aramex office, such as BOM or DEL.'],
        ];
    }

    public static function services(): array
    {
        return [['code' => 'PPX', 'name' => 'Priority Parcel Express', 'mode' => 'international', 'cod' => false, 'reverse' => false, 'multi' => false, 'max_weight_g' => null, 'divisor' => 5000]];
    }

    private function call(string $op, string $path, array $json)
    {
        $host = $this->live() ? 'https://ws.aramex.net' : 'https://ws.dev.aramex.net';

        return $this->http->call($op, 'POST', $host.$path, ['timeout' => 45, 'json' => ['ClientInfo' => ['UserName' => $this->credential('username'), 'Password' => $this->credential('password'), 'Version' => 'v1.0', 'AccountNumber' => $this->credential('account_number'), 'AccountPin' => $this->credential('account_pin'),
            'AccountEntity' => strtoupper($this->credential('account_entity')), 'AccountCountryCode' => 'IN', 'Source' => 24]] + $json]);
    }

    /** Aramex answers 200 for errors too, and explains them in Notifications. */
    private static function why($r, array ...$places): string
    {
        $all = [];
        foreach ([$r->json('Notifications', []), ...$places] as $list) {
            foreach (is_array($list) ? $list : [] as $n) {
                $all[] = trim(($n['Code'] ?? '').' '.($n['Message'] ?? ''));
            }
        }

        return implode(' ', array_unique(array_filter($all))) ?: 'Aramex refused this without a reason.';
    }

    private static function no($r, array ...$places): Result
    {
        return $r->ok() ? Result::refused('provider_refused', self::why($r, ...$places), $r->requestId) : $r->failure();
    }

    private static function date(CarbonImmutable $at): string
    {
        return '/Date('.$at->getTimestampMs().'+0530)/';
    }

    private static function address(array $a, array $lines = []): array
    {
        return ['Line1' => $lines[0] ?? '', 'Line2' => $lines[1] ?? '', 'Line3' => $lines[2] ?? '', 'City' => $a['city'], 'StateOrProvinceCode' => self::region($a) ?? '', 'PostCode' => (string) $a['postal_code'], 'CountryCode' => $a['country']];
    }

    private static function contact(array $a, string $company): array
    {
        return ['PersonName' => $a['name'], 'CompanyName' => $company, 'PhoneNumber1' => self::digits($a['phone']), 'CellPhone' => self::digits($a['phone']), 'EmailAddress' => (string) ($a['email'] ?? ''), 'Type' => ''];
    }

    private static function details(array $s): array
    {
        $p = $s['packages'][0];

        return ['Dimensions' => ['Length' => ceil($p['length_mm'] / 10), 'Width' => ceil($p['width_mm'] / 10), 'Height' => ceil($p['height_mm'] / 10), 'Unit' => 'CM'], 'ActualWeight' => ['Unit' => 'KG', 'Value' => self::kg($s)], 'NumberOfPieces' => 1, 'ProductGroup' => 'EXP', 'ProductType' => $s['service_code'], 'PaymentType' => 'P', 'PaymentOptions' => '',
            'Services' => '', 'DescriptionOfGoods' => mb_substr($s['customs']['description'] ?: implode(', ', array_column($s['items'], 'customs_description')), 0, 100), 'GoodsOriginCountry' => $s['items'][0]['origin_country'] ?? 'IN', 'CustomsValueAmount' => ['CurrencyCode' => $s['currency'], 'Value' => self::rupees($s['value_minor'])]];
    }

    public function check(): Result
    {
        // Asks for a number that cannot exist. A wrong login is named as an error.
        $r = $this->call('check', '/shippingapi/tracking/service_1_0.svc/json/TrackShipments', ['Shipments' => ['0000000000'], 'GetLastTrackingUpdateOnly' => true]);

        return $r->ok() && $r->json('HasErrors') === false ? Result::ok([], $r->requestId) : self::no($r);
    }

    public function rates(array $q): Result
    {
        return Result::unavailable('Aramex prices are not read by API. Add your contract as a rate card.');
    }

    public function book(array $s): Result
    {
        if ($no = self::blocked($s)) {
            return $no;
        }
        $from = self::lines($s['from'], 50);
        $to = self::lines($s['to'], 50);
        if (! $from || ! $to) {
            return self::tooLong('Aramex', 50);
        }
        $now = CarbonImmutable::now('Asia/Kolkata');
        $kg = self::lineWeights($s);
        $party = fn (array $a, array $lines, string $company, string $account) => ['Reference1' => $s['reference'], 'AccountNumber' => $account, 'PartyAddress' => self::address($a, $lines), 'Contact' => self::contact($a, $company)];
        // ForeignHAWB is unique for Aramex, so the same shipment cannot be booked twice.
        $r = $this->call('book', '/shippingapi.v2/shipping/service_1_0.svc/json/CreateShipments', ['LabelInfo' => ['ReportID' => 9201, 'ReportType' => 'URL'], 'Shipments' => [['Reference1' => $s['reference'], 'Reference2' => $s['invoice_number'], 'ForeignHAWB' => $s['reference'], 'TransportType' => 0,
            'Shipper' => $party($s['from'], $from, $s['customs']['company'], $this->credential('account_number')), 'Consignee' => $party($s['to'], $to, $s['to']['name'], ''), 'ShippingDateTime' => self::date($now), 'DueDate' => self::date($now->addDays(7)), 'Comments' => '',
            'Details' => self::details($s) + ['Items' => array_map(fn ($i, $n) => ['PackageType' => 'Box', 'Quantity' => $i['quantity'], 'Weight' => ['Unit' => 'KG', 'Value' => $kg[$n]], 'Comments' => mb_substr($i['customs_description'] ?: $i['name'], 0, 100)], $s['items'], array_keys($s['items']))]]]]);
        if (! $r->ok()) {
            return $r->failure();
        }
        $x = $r->json('Shipments.0', []);
        if (($x['HasErrors'] ?? null) === false && ! empty($x['ID'])) {
            $file = ! empty($x['ShipmentLabel']['LabelURL']) ? FileFetch::pdf($x['ShipmentLabel']['LabelURL'], $r->requestId) : null;

            return Result::ok(['awbs' => [(string) $x['ID']], 'provider_ref' => (string) $x['ID']] + ($file?->isOk() ? ['label' => $file->data] : []), $r->requestId);
        }

        return $r->json('HasErrors') === true || ($x['HasErrors'] ?? false) === true ? self::no($r, $x['Notifications'] ?? []) : Result::unknown('Aramex answered without a waybill number.', $r->requestId);
    }

    public function label(string $awb, ?string $providerRef): Result
    {
        $r = $this->call('label', '/shippingapi.v2/shipping/service_1_0.svc/json/PrintLabel', ['ShipmentNumber' => $awb, 'LabelInfo' => ['ReportID' => 9201, 'ReportType' => 'URL']]);

        return $r->ok() && $r->json('ShipmentLabel.LabelURL') ? FileFetch::pdf($r->json('ShipmentLabel.LabelURL'), $r->requestId) : self::no($r);
    }

    public function pickup(array $p): Result
    {
        $w = $p['warehouse'];
        $lines = self::lines($w, 50);
        if (! $lines) {
            return self::tooLong('Aramex', 50);
        }
        $at = fn (string $time) => self::date(CarbonImmutable::parse($p['date'].' '.$time, 'Asia/Kolkata'));
        $r = $this->call('pickup', '/shippingapi.v2/shipping/service_1_0.svc/json/CreatePickup', ['Pickup' => ['Reference1' => $p['date'].' '.$w['code'], 'PickupAddress' => self::address($w, $lines), 'PickupContact' => self::contact($w, $w['warehouse_name']), 'PickupLocation' => 'Reception', 'PickupDate' => $at($p['slot_start'] ?? '14:00'), 'ReadyTime' => $at($p['slot_start'] ?? '14:00'),
            'LastPickupTime' => $at($p['slot_end'] ?? '18:00'), 'ClosingTime' => $at($p['slot_end'] ?? '18:00'), 'Status' => 'Ready', 'PickupItems' => [['ProductGroup' => 'EXP', 'ProductType' => $p['shipments'][0]['service_code'], 'Payment' => 'P', 'NumberOfShipments' => count($p['shipments']), 'NumberOfPieces' => $p['packages'],
                'ShipmentWeight' => ['Unit' => 'KG', 'Value' => round($p['weight_g'] / 1000, 3)]]]]]);
        $id = $r->json('ProcessedPickup.ID');

        return $r->ok() && $r->json('HasErrors') === false && $id ? Result::ok(['pickup_id' => (string) $id], $r->requestId) : self::no($r, (array) $r->json('ProcessedPickup.Notifications', []));
    }

    public function cancel(string $awb, ?string $providerRef, bool $reverse = false): Result
    {
        return Result::unavailable('Aramex documents no way to cancel a waybill by API. Keep the parcel and tell Aramex to void the waybill.');
    }

    public function track(string $awb): Result
    {
        return $this->trackMany([$awb])[$awb];
    }

    public function trackMany(array $awbs): array
    {
        $out = [];
        foreach (array_chunk($awbs, 50) as $chunk) {
            $r = $this->call('track', '/shippingapi/tracking/service_1_0.svc/json/TrackShipments', ['Shipments' => array_map('strval', $chunk), 'GetLastTrackingUpdateOnly' => false]);
            $by = collect($r->ok() && is_array($r->json('TrackingResults')) ? $r->json('TrackingResults') : [])->keyBy(fn ($x) => (string) ($x['Key'] ?? ''));
            foreach ($chunk as $a) {
                $list = $by->get($a)['Value'] ?? null;
                $out[$a] = match (true) {
                    ! $r->ok() => $r->failure(),
                    $r->json('HasErrors') === true => self::no($r),
                    ! $list => Result::refused('not_found', 'Aramex has no tracking for this number yet.', $r->requestId),
                    default => Result::ok(['events' => array_values(array_filter(array_map(fn ($e) => ['status' => trim(($e['UpdateCode'] ?? '').' '.($e['UpdateDescription'] ?? '')), 'text' => (string) ($e['UpdateDescription'] ?? ''), 'code' => $e['UpdateCode'] ?? null, 'remarks' => ($e['Comments'] ?? '') ?: null, 'location' => ($e['UpdateLocation'] ?? '') ?: null,
                        'at' => self::when($e['UpdateDateTime'] ?? null), 'canonical' => self::map((string) ($e['UpdateDescription'] ?? ''))], $list), fn ($e) => $e['at']))], $r->requestId),
                };
            }
        }

        return $out;
    }

    private static function when(?string $t): ?string
    {
        return preg_match('~^/Date\((\d+)([+-]\d{4})?\)/$~', (string) $t, $m) ? CarbonImmutable::createFromTimestampMsUTC((int) $m[1])->toIso8601ZuluString() : self::ist($t);
    }

    public static function map(string $text): string
    {
        $t = strtolower($text);

        return match (true) {
            str_contains($t, 'not delivered'), str_contains($t, 'undelivered'), str_contains($t, 'attempted delivery') => 'ndr',
            preg_match('/return(ed)? to (shipper|origin)/', $t) === 1 => 'rto_initiated',
            preg_match('/^(shipment )?delivered\b/', $t) === 1 => 'delivered',
            str_contains($t, 'out for delivery') => 'out_for_delivery',
            preg_match('/^(shipment )?picked up\b/', $t) === 1 => 'picked_up',
            preg_match('/\b(departed|received at (origin|destination) facility|in transit)\b/', $t) === 1 => 'in_transit',
            default => 'info',
        };
    }

    public static function webhookHelp(): string
    {
        return 'Not needed. Tracking is fetched every 30 minutes.';
    }

    public function verifyWebhook(array $headers, string $body, string $secret): bool
    {
        return false;
    }
}
