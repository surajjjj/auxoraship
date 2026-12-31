<?php

namespace App\Modules\Connectors\Couriers;

use App\Modules\Connectors\CourierAdapter;
use App\Modules\Connectors\Result;
use Carbon\CarbonImmutable;

/** DHL Express for parcels from India to other countries. Built from MyDHL API 3.4.1, https://developer.dhl.com/api-reference/dhl-express-mydhl-api */
final class Dhl extends CourierAdapter
{
    use Abroad;

    public static function code(): string
    {
        return 'dhl';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'username', 'label' => 'API key', 'type' => 'text', 'required' => true, 'help' => 'MyDHL API user name from developer.dhl.com. It is not your MyDHL+ login.'],
            ['key' => 'password', 'label' => 'API secret', 'type' => 'password', 'required' => true],
            ['key' => 'account_number', 'label' => 'DHL Express account number', 'type' => 'text', 'required' => true],
        ];
    }

    public static function services(): array
    {
        return [['code' => 'P', 'name' => 'Express Worldwide', 'mode' => 'international', 'cod' => false, 'reverse' => false, 'multi' => false, 'max_weight_g' => 70000, 'divisor' => 5000]];
    }

    private function call(string $op, string $method, string $path, array $o = [])
    {
        return $this->http->call($op, $method, 'https://express.api.dhl.com/mydhlapi'.($this->live() ? '' : '/test').$path, $o + ['timeout' => 45, 'basic' => [$this->credential('username'), $this->credential('password')], 'headers' => ['x-version' => '3.4.1']]);
    }

    private static function no($r, string $else = ''): Result
    {
        $more = array_filter((array) $r->json('additionalDetails', []), 'is_string');

        return $r->failure($r->ok() ? $else : trim(($r->json('detail') ?? '').' '.implode(' ', $more)));
    }

    private function accounts(): array
    {
        return [['typeCode' => 'shipper', 'number' => $this->credential('account_number')]];
    }

    public function check(): Result
    {
        $day = CarbonImmutable::now('Asia/Kolkata')->nextWeekday()->toDateString();
        $r = $this->call('check', 'GET', '/rates', ['query' => ['accountNumber' => $this->credential('account_number'), 'originCountryCode' => 'IN', 'originPostalCode' => '110001', 'originCityName' => 'New Delhi', 'destinationCountryCode' => 'GB', 'destinationPostalCode' => 'SW1A 1AA', 'destinationCityName' => 'London',
            'weight' => 1, 'length' => 10, 'width' => 10, 'height' => 10, 'plannedShippingDate' => $day, 'isCustomsDeclarable' => 'true', 'unitOfMeasurement' => 'metric']]);

        return $r->ok() && is_array($r->json('products')) ? Result::ok([], $r->requestId) : self::no($r, 'DHL answered without a price list.');
    }

    public function rates(array $q): Result
    {
        $s = $q['shipment'];
        if (! $s || empty($s['customs'])) {
            return Result::unavailable('DHL prices need the full order with its address.');
        }
        $p = $s['packages'][0];
        $day = CarbonImmutable::now('Asia/Kolkata');
        $r = $this->call('rates', 'GET', '/rates', ['query' => ['accountNumber' => $this->credential('account_number'), 'originCountryCode' => $s['from']['country'], 'originPostalCode' => $s['from']['postal_code'], 'originCityName' => $s['from']['city'], 'destinationCountryCode' => $s['to']['country'],
            'destinationPostalCode' => $s['to']['postal_code'], 'destinationCityName' => $s['to']['city'], 'weight' => self::kg($s), 'length' => ceil($p['length_mm'] / 10), 'width' => ceil($p['width_mm'] / 10), 'height' => ceil($p['height_mm'] / 10), 'plannedShippingDate' => $day->toDateString(),
            'isCustomsDeclarable' => 'true', 'unitOfMeasurement' => 'metric', 'nextBusinessDay' => 'true']]);
        if (! $r->ok() && $r->status !== 404) {
            return self::no($r);
        }
        $by = collect($r->ok() ? $r->json('products', []) : [])->keyBy('productCode');

        return Result::ok(['quotes' => array_map(function ($code) use ($by, $day) {
            $x = $by->get($code);
            if (! $x) {
                return ['service_code' => $code, 'status' => 'not_serviceable', 'error' => 'DHL does not offer this service for this address.'];
            }
            $price = collect($x['totalPrice'] ?? [])->firstWhere('currencyType', 'BILLC');
            $parts = collect($x['totalPriceBreakdown'] ?? [])->firstWhere('currencyType', 'BILLC')['priceBreakdown'] ?? [];
            $eta = $x['deliveryCapabilities']['estimatedDeliveryDateAndTime'] ?? null;

            return self::quote($code, $price['price'] ?? null, $price['priceCurrency'] ?? null, collect($parts)->firstWhere('typeCode', 'STTXA')['price'] ?? 0, $eta ? (int) ceil($day->startOfDay()->diffInDays(CarbonImmutable::parse(substr($eta, 0, 10), 'Asia/Kolkata'))) : null);
        }, $q['services'])], $r->requestId);
    }

    private static function party(array $a, array $lines, ?string $company = null): array
    {
        $post = ['postalCode' => (string) $a['postal_code'], 'cityName' => mb_substr($a['city'], 0, 45), 'countryCode' => $a['country']];
        foreach ($lines as $n => $l) {
            $post['addressLine'.($n + 1)] = $l;
        }
        if ($state = self::region($a)) {
            $post['provinceCode'] = $state;
        }

        return ['postalAddress' => $post, 'contactInformation' => array_filter(['email' => mb_substr((string) ($a['email'] ?? ''), 0, 70), 'phone' => (string) $a['phone'], 'companyName' => mb_substr($company ?: $a['name'], 0, 100), 'fullName' => $a['name']])];
    }

    private static function box(array $p): array
    {
        return ['weight' => round($p['weight_g'] / 1000, 3), 'dimensions' => ['length' => ceil($p['length_mm'] / 10), 'width' => ceil($p['width_mm'] / 10), 'height' => ceil($p['height_mm'] / 10)]];
    }

    public function book(array $s): Result
    {
        if ($no = self::blocked($s)) {
            return $no;
        }
        $from = self::lines($s['from'], 45);
        $to = self::lines($s['to'], 45);
        if (! $from || ! $to) {
            return self::tooLong('DHL', 45);
        }
        $reason = ['sale' => 'commercial_purpose_or_sale', 'gift' => 'gift', 'sample' => 'sample', 'return' => 'return', 'repair' => 'temporary'][$s['customs']['purpose']] ?? 'commercial_purpose_or_sale';
        $kg = self::lineWeights($s);
        // DHL refuses a time that has passed by the time it reads the request.
        $at = CarbonImmutable::now('Asia/Kolkata')->addHours(2);
        $at = $at->hour >= 18 || $at->isSunday() ? $at->addDay()->setTime(12, 0) : $at;
        $at = $at->isSunday() ? $at->addDay() : $at;
        $what = preg_replace('/[^\x20-\x7E]/', '', $s['customs']['description'] ?: implode(', ', array_column($s['items'], 'customs_description')));
        $r = $this->call('book', 'POST', '/shipments', ['json' => ['plannedShippingDateAndTime' => $at->format('Y-m-d\TH:i:s').' GMT+05:30', 'pickup' => ['isRequested' => false], 'productCode' => $s['service_code'], 'accounts' => $this->accounts(),
            'outputImageProperties' => ['encodingFormat' => 'pdf', 'imageOptions' => [['typeCode' => 'label', 'templateName' => 'ECOM26_84_001'], ['typeCode' => 'waybillDoc', 'isRequested' => false]]],
            'customerReferences' => [['value' => $s['reference'], 'typeCode' => 'CU']],
            'customerDetails' => ['shipperDetails' => self::party($s['from'], $from, $s['customs']['company']), 'receiverDetails' => self::party($s['to'], $to)],
            'content' => ['packages' => [self::box($s['packages'][0])], 'isCustomsDeclarable' => true, 'declaredValue' => self::rupees($s['value_minor']), 'declaredValueCurrency' => $s['currency'], 'description' => mb_substr(trim($what) ?: 'Goods', 0, 70), 'incoterm' => $s['customs']['terms'], 'unitOfMeasurement' => 'metric',
                'exportDeclarations' => [['incoterm' => $s['customs']['terms'], 'exportReasonType' => $reason, 'shipmentType' => $s['customs']['purpose'] === 'gift' ? 'personal' : 'commercial', 'invoice' => ['number' => mb_substr($s['invoice_number'], 0, 35), 'date' => $s['invoice_date'], 'totalNetWeight' => round(array_sum($kg), 3), 'totalGrossWeight' => self::kg($s)],
                    'lineItems' => array_map(fn ($i, $n) => ['number' => $n + 1, 'description' => mb_substr($i['customs_description'] ?: $i['name'], 0, 512), 'price' => self::rupees($i['price_minor']), 'quantity' => ['value' => $i['quantity'], 'unitOfMeasurement' => 'PCS'], 'commodityCodes' => [['typeCode' => 'outbound', 'value' => $i['hsn']]],
                        'exportReasonType' => $reason, 'manufacturerCountry' => $i['origin_country'] ?? 'IN', 'weight' => ['netValue' => $kg[$n], 'grossValue' => $kg[$n]]], $s['items'], array_keys($s['items']))]]]]]);
        if (! $r->ok()) {
            return self::no($r);
        }
        $awb = $r->json('shipmentTrackingNumber');
        if (! $awb) {
            return Result::unknown('DHL answered without a waybill number.', $r->requestId);
        }
        $doc = collect($r->json('documents', []))->first(fn ($d) => ($d['typeCode'] ?? 'label') === 'label');
        $file = ! empty($doc['content']) ? FileFetch::accept((string) base64_decode($doc['content']), $r->requestId) : null;

        return Result::ok(['awbs' => [(string) $awb], 'provider_ref' => (string) $awb] + ($file?->isOk() ? ['label' => $file->data] : []), $r->requestId);
    }

    public function resolve(array $s, \DateTimeInterface $attemptedAt): Result
    {
        $at = CarbonImmutable::instance($attemptedAt)->setTimezone('Asia/Kolkata');
        $r = $this->call('find', 'GET', '/tracking', ['query' => ['shipmentReference' => $s['reference'], 'shipmentReferenceType' => 'CU', 'shipperAccountNumber' => $this->credential('account_number'), 'dateRangeFrom' => $at->subDay()->toDateString(), 'dateRangeTo' => $at->addDays(2)->toDateString()]]);
        $awb = $r->ok() ? $r->json('shipments.0.shipmentTrackingNumber') : null;

        return $awb ? Result::ok(['awbs' => [(string) $awb], 'provider_ref' => (string) $awb], $r->requestId) : Result::unknown('DHL does not show this shipment yet. Check it in MyDHL+ before booking again.', $r->requestId);
    }

    public function pickup(array $p): Result
    {
        $w = $p['warehouse'];
        $lines = self::lines($w, 45);
        if (! $lines) {
            return self::tooLong('DHL', 45);
        }
        $each = max(0.001, round($p['weight_g'] / 1000 / max(1, $p['packages']), 3));
        $r = $this->call('pickup', 'POST', '/pickups', ['json' => ['plannedPickupDateAndTime' => $p['date'].'T'.($p['slot_start'] ?? '14:00').':00 GMT+05:30', 'closeTime' => $p['slot_end'] ?? '18:00', 'locationType' => 'business', 'accounts' => $this->accounts(),
            'customerDetails' => ['shipperDetails' => self::party($w, $lines, $w['warehouse_name'])],
            'shipmentDetails' => [['productCode' => $p['shipments'][0]['service_code'], 'isCustomsDeclarable' => false, 'unitOfMeasurement' => 'metric', 'packages' => array_fill(0, max(1, $p['packages']), ['weight' => $each])]]]]);
        $id = $r->json('dispatchConfirmationNumbers.0');

        return $r->ok() && $id ? Result::ok(['pickup_id' => (string) $id], $r->requestId) : self::no($r, 'DHL did not return a pickup number.');
    }

    public function cancel(string $awb, ?string $providerRef, bool $reverse = false): Result
    {
        return Result::unavailable('DHL has no way to cancel a waybill by API. DHL charges only for parcels it receives, so keep the parcel and void the waybill in MyDHL+.');
    }

    public function track(string $awb): Result
    {
        $r = $this->call('track', 'GET', '/shipments/'.rawurlencode($awb).'/tracking', ['query' => ['trackingView' => 'all-checkpoints', 'levelOfDetail' => 'shipment', 'requestGMTOffsetPerEvent' => 'true']]);
        if (! $r->ok()) {
            return $r->status === 404 ? Result::refused('not_found', 'DHL has no tracking for this number yet.', $r->requestId) : self::no($r);
        }
        $x = $r->json('shipments.0', []);

        return Result::ok(['promised_on' => substr((string) ($x['estimatedDeliveryDate'] ?? ''), 0, 10) ?: null, 'events' => array_values(array_filter(array_map(function ($e) {
            // The time is local to the place of the scan. The offset is used when DHL sends it.
            $when = trim(($e['date'] ?? '').' '.($e['time'] ?? '')).($e['GMTOffset'] ?? '');

            return ['status' => trim(($e['typeCode'] ?? '').' '.($e['description'] ?? '')), 'text' => (string) ($e['description'] ?? ''), 'code' => $e['typeCode'] ?? null, 'remarks' => $e['remarks'][0]['value'] ?? null, 'location' => $e['serviceArea'][0]['description'] ?? null,
                'at' => empty($e['date']) ? null : self::ist($when), 'canonical' => self::map((string) ($e['typeCode'] ?? ''))];
        }, $x['events'] ?? []), fn ($e) => $e['at']))], $r->requestId);
    }

    /** Codes from the reference data list trackingEventCode. */
    public static function map(string $code): string
    {
        return match ($code) {
            'PU' => 'picked_up', 'AF', 'AR', 'CR', 'DF', 'PL', 'TR', 'IC' => 'in_transit', 'WC' => 'out_for_delivery', 'OK' => 'delivered', 'BA', 'CA', 'CM', 'ND', 'NH', 'RD' => 'ndr', 'RT' => 'rto_initiated', 'DD', 'DM' => 'damaged', default => 'info',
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
