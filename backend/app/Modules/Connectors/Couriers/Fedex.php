<?php

namespace App\Modules\Connectors\Couriers;

use App\Modules\Connectors\CourierAdapter;
use App\Modules\Connectors\LoginFailed;
use App\Modules\Connectors\Result;
use Carbon\CarbonImmutable;

/** FedEx for parcels from India to other countries. Built from the Ship, Rate, Pickup and Track documents at https://developer.fedex.com */
final class Fedex extends CourierAdapter
{
    use Abroad;

    public static function code(): string
    {
        return 'fedex';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'client_id', 'label' => 'API key', 'type' => 'text', 'required' => true, 'help' => 'From your project at developer.fedex.com. The project needs Ship, Rate, Pickup and Track.'],
            ['key' => 'client_secret', 'label' => 'Secret key', 'type' => 'password', 'required' => true],
            ['key' => 'account_number', 'label' => 'FedEx account number', 'type' => 'text', 'required' => true],
        ];
    }

    public static function services(): array
    {
        $s = ['mode' => 'international', 'cod' => false, 'reverse' => false, 'multi' => false, 'max_weight_g' => 68000, 'divisor' => 5000];

        return [['code' => 'FEDEX_INTERNATIONAL_PRIORITY', 'name' => 'International Priority'] + $s, ['code' => 'INTERNATIONAL_ECONOMY', 'name' => 'International Economy'] + $s];
    }

    private function call(string $op, string $method, string $path, array $json)
    {
        $base = $this->live() ? 'https://apis.fedex.com' : 'https://apis-sandbox.fedex.com';
        $token = $this->token(function () use ($base) {
            $r = $this->http->call('login', 'POST', $base.'/oauth/token', ['secret' => true, 'form' => ['grant_type' => 'client_credentials', 'client_id' => $this->credential('client_id'), 'client_secret' => $this->credential('client_secret')]]);
            if (! $r->ok() || ! $r->json('access_token')) {
                throw new LoginFailed('FedEx did not accept the login: '.($r->json('errors.0.message') ?? $r->error ?? 'error '.$r->status), in_array($r->status, [400, 401, 403], true));
            }

            return [$r->json('access_token'), (int) $r->json('expires_in', 3600)];
        });

        return $this->http->call($op, $method, $base.$path, ['json' => $json, 'timeout' => 45, 'headers' => ['Authorization' => 'Bearer '.$token, 'x-locale' => 'en_US']]);
    }

    private static function no($r, string $else): Result
    {
        return $r->failure((string) ($r->json('errors.0.message') ?? ($r->ok() ? $else : '')));
    }

    public function check(): Result
    {
        // Asks for a number that cannot exist. A good login gets an answer about it.
        $r = $this->call('check', 'POST', '/track/v1/trackingnumbers', ['includeDetailedScans' => false, 'trackingInfo' => [['trackingNumberInfo' => ['trackingNumber' => '000000000000']]]]);

        return $r->ok() || ($r->status === 400 && $r->json('errors.0.code')) ? Result::ok([], $r->requestId) : self::no($r, '');
    }

    private function account(): array
    {
        return ['value' => $this->credential('account_number')];
    }

    private static function address(array $a, array $lines = []): array
    {
        return array_filter(['streetLines' => $lines, 'city' => $a['city'], 'stateOrProvinceCode' => self::region($a), 'postalCode' => $a['postal_code'], 'countryCode' => $a['country']]);
    }

    private static function party(array $a, array $lines, ?string $company = null): array
    {
        return ['contact' => array_filter(['personName' => mb_substr($a['name'], 0, 70), 'phoneNumber' => self::digits($a['phone']), 'companyName' => $company, 'emailAddress' => $a['email'] ?? null]), 'address' => self::address($a, $lines)];
    }

    private static function box(array $p): array
    {
        return ['weight' => ['units' => 'KG', 'value' => round($p['weight_g'] / 1000, 2)], 'dimensions' => ['length' => (int) ceil($p['length_mm'] / 10), 'width' => (int) ceil($p['width_mm'] / 10), 'height' => (int) ceil($p['height_mm'] / 10), 'units' => 'CM']];
    }

    private static function customs(array $s): array
    {
        $kg = self::lineWeights($s);

        return ['isDocumentOnly' => false, 'dutiesPayment' => ['paymentType' => $s['customs']['terms'] === 'DDP' ? 'SENDER' : 'RECIPIENT'], 'totalCustomsValue' => ['amount' => self::rupees($s['value_minor']), 'currency' => $s['currency']],
            'commercialInvoice' => ['shipmentPurpose' => ['sale' => 'SOLD', 'gift' => 'GIFT', 'sample' => 'SAMPLE', 'repair' => 'REPAIR_AND_RETURN'][$s['customs']['purpose']] ?? 'NOT_SOLD', 'termsOfSale' => $s['customs']['terms'],
                'customerReferences' => [['customerReferenceType' => 'INVOICE_NUMBER', 'value' => $s['invoice_number']]]],
            'commodities' => array_map(fn ($i, $n) => ['description' => mb_substr($i['customs_description'] ?: $i['name'], 0, 450), 'countryOfManufacture' => $i['origin_country'] ?? 'IN', 'harmonizedCode' => $i['hsn'], 'quantity' => $i['quantity'], 'quantityUnits' => 'PCS', 'numberOfPieces' => 1,
                'unitPrice' => ['amount' => self::rupees($i['price_minor']), 'currency' => $s['currency']], 'customsValue' => ['amount' => self::rupees($i['price_minor'] * $i['quantity']), 'currency' => $s['currency']], 'weight' => ['units' => 'KG', 'value' => $kg[$n]]], $s['items'], array_keys($s['items']))];
    }

    public function rates(array $q): Result
    {
        $s = $q['shipment'];
        if (! $s || empty($s['customs'])) {
            return Result::unavailable('FedEx prices need the full order with its address and goods.');
        }
        $r = $this->call('rates', 'POST', '/rate/v1/rates/quotes', ['accountNumber' => $this->account(), 'rateRequestControlParameters' => ['returnTransitTimes' => true], 'requestedShipment' => ['shipper' => ['address' => self::address($s['from'])], 'recipient' => ['address' => self::address($s['to'])],
            'preferredCurrency' => 'INR', 'rateRequestType' => ['ACCOUNT', 'PREFERRED'], 'pickupType' => 'USE_SCHEDULED_PICKUP', 'packagingType' => 'YOUR_PACKAGING', 'requestedPackageLineItems' => array_map(self::box(...), $s['packages']), 'customsClearanceDetail' => array_intersect_key(self::customs($s), ['dutiesPayment' => 1, 'commodities' => 1])]]);
        if (! $r->ok()) {
            return self::no($r, '');
        }
        $by = collect($r->json('output.rateReplyDetails', []))->keyBy('serviceType');

        return Result::ok(['quotes' => array_map(function ($code) use ($by) {
            $x = $by->get($code);
            if (! $x) {
                return ['service_code' => $code, 'status' => 'not_serviceable', 'error' => 'FedEx does not offer this service for this address.'];
            }
            $price = fn ($d) => $d['currency'] ?? $d['shipmentRateDetail']['currency'] ?? null;
            $all = collect($x['ratedShipmentDetails'] ?? []);
            $d = $all->first(fn ($d) => $price($d) === 'INR') ?? $all->first() ?? [];
            $days = array_search($x['commit']['daysInTransit'] ?? $x['operationalDetail']['transitTime'] ?? '', ['', 'ONE_DAY', 'TWO_DAYS', 'THREE_DAYS', 'FOUR_DAYS', 'FIVE_DAYS', 'SIX_DAYS', 'SEVEN_DAYS', 'EIGHT_DAYS', 'NINE_DAYS', 'TEN_DAYS'], true);

            return self::quote($code, $d['totalNetCharge'] ?? null, $price($d), isset($d['totalNetFedExCharge']) ? $d['totalNetCharge'] - $d['totalNetFedExCharge'] : 0, $days ?: null);
        }, $q['services'])], $r->requestId);
    }

    public function book(array $s): Result
    {
        if ($no = self::blocked($s)) {
            return $no;
        }
        $from = self::lines($s['from'], 35);
        $to = self::lines($s['to'], 35);
        if (! $from || ! $to) {
            return self::tooLong('FedEx', 35);
        }
        $box = self::box($s['packages'][0]) + ['customerReferences' => [['customerReferenceType' => 'CUSTOMER_REFERENCE', 'value' => $s['reference']]]];
        $r = $this->call('book', 'POST', '/ship/v1/shipments', ['labelResponseOptions' => 'LABEL', 'accountNumber' => $this->account(), 'requestedShipment' => ['shipper' => self::party($s['from'], $from, $s['customs']['company']), 'recipients' => [self::party($s['to'], $to)],
            'shipDatestamp' => CarbonImmutable::now('Asia/Kolkata')->toDateString(), 'serviceType' => $s['service_code'], 'packagingType' => 'YOUR_PACKAGING', 'pickupType' => 'USE_SCHEDULED_PICKUP', 'blockInsightVisibility' => false, 'shippingChargesPayment' => ['paymentType' => 'SENDER'],
            'labelSpecification' => ['imageType' => 'PDF', 'labelStockType' => 'PAPER_4X6'], 'customsClearanceDetail' => self::customs($s), 'requestedPackageLineItems' => [$box]]]);
        if (! $r->ok()) {
            return self::no($r, '');
        }
        $t = $r->json('output.transactionShipments.0');
        $awb = $t['pieceResponses'][0]['trackingNumber'] ?? $t['masterTrackingNumber'] ?? null;
        if (! $awb) {
            return Result::unknown('FedEx answered without a tracking number.', $r->requestId);
        }
        $label = null;
        foreach ($t['pieceResponses'][0]['packageDocuments'] ?? [] as $d) {
            $file = ! empty($d['encodedLabel']) ? FileFetch::accept((string) base64_decode($d['encodedLabel']), $r->requestId) : null;
            $label ??= $file?->isOk() ? $file->data : null;
        }

        return Result::ok(['awbs' => [(string) $awb], 'provider_ref' => (string) ($t['masterTrackingNumber'] ?? $awb)] + ($label ? ['label' => $label] : []), $r->requestId);
    }

    public function resolve(array $s, \DateTimeInterface $attemptedAt): Result
    {
        $at = CarbonImmutable::instance($attemptedAt)->setTimezone('Asia/Kolkata');
        $r = $this->call('find', 'POST', '/track/v1/referencenumbers', ['includeDetailedScans' => false, 'referencesInformation' => ['type' => 'CUSTOMER_REFERENCE', 'value' => $s['reference'], 'accountNumber' => $this->credential('account_number'), 'carrierCode' => 'FDXE',
            'shipDateBegin' => $at->subDay()->toDateString(), 'shipDateEndDate' => $at->addDay()->toDateString()]]);
        $awb = $r->ok() ? $r->json('output.completeTrackResults.0.trackingNumber') : null;

        // FedEx can take hours to show a new shipment, so silence proves nothing.
        return $awb && ! $r->json('output.completeTrackResults.0.trackResults.0.error') ? Result::ok(['awbs' => [(string) $awb], 'provider_ref' => (string) $awb], $r->requestId) : Result::unknown('FedEx does not show this shipment yet. Check it in FedEx Ship Manager before booking again.', $r->requestId);
    }

    public function pickup(array $p): Result
    {
        $w = $p['warehouse'];
        $lines = self::lines($w, 35);
        if (! $lines) {
            return self::tooLong('FedEx', 35);
        }
        $r = $this->call('pickup', 'POST', '/pickup/v1/pickups', ['associatedAccountNumber' => $this->account(), 'carrierCode' => 'FDXE', 'countryRelationships' => 'INTERNATIONAL', 'packageCount' => $p['packages'], 'totalWeight' => ['units' => 'KG', 'value' => round($p['weight_g'] / 1000, 2)],
            'originDetail' => ['pickupAddressType' => 'OTHER', 'pickupLocation' => ['contact' => ['personName' => $w['name'], 'phoneNumber' => self::digits($w['phone']), 'companyName' => $w['warehouse_name']], 'address' => self::address($w, $lines)],
                'readyDateTimestamp' => $p['date'].'T'.($p['slot_start'] ?? '14:00').':00Z', 'customerCloseTime' => ($p['slot_end'] ?? '18:00').':00']]);

        return $r->ok() && $r->json('output.pickupConfirmationCode') ? Result::ok(['pickup_id' => (string) $r->json('output.pickupConfirmationCode')], $r->requestId) : self::no($r, 'FedEx did not return a pickup number.');
    }

    public function cancel(string $awb, ?string $providerRef, bool $reverse = false): Result
    {
        $r = $this->call('cancel', 'PUT', '/ship/v1/shipments/cancel', ['accountNumber' => $this->account(), 'senderCountryCode' => 'IN', 'deletionControl' => 'DELETE_ALL_PACKAGES', 'trackingNumber' => $providerRef ?: $awb]);

        return $r->ok() && $r->json('output.cancelledShipment') === true ? Result::ok([], $r->requestId) : self::no($r, (string) $r->json('output.message', 'FedEx did not cancel this shipment.'));
    }

    public function track(string $awb): Result
    {
        return $this->trackMany([$awb])[$awb];
    }

    public function trackMany(array $awbs): array
    {
        $out = [];
        foreach (array_chunk($awbs, 30) as $chunk) {
            $r = $this->call('track', 'POST', '/track/v1/trackingnumbers', ['includeDetailedScans' => true, 'trackingInfo' => array_map(fn ($a) => ['trackingNumberInfo' => ['trackingNumber' => (string) $a]], $chunk)]);
            $by = collect($r->ok() ? $r->json('output.completeTrackResults', []) : [])->keyBy(fn ($x) => (string) ($x['trackingNumber'] ?? ''));
            foreach ($chunk as $a) {
                $t = $by->get($a)['trackResults'][0] ?? null;
                $out[$a] = match (true) {
                    ! $r->ok() => self::no($r, ''),
                    ! $t || ! empty($t['error']) => Result::refused('not_found', (string) ($t['error']['message'] ?? 'FedEx has no tracking for this number yet.'), $r->requestId),
                    default => Result::ok(['events' => self::events($t), 'promised_on' => substr((string) (collect($t['dateAndTimes'] ?? [])->firstWhere('type', 'ESTIMATED_DELIVERY')['dateTime'] ?? ''), 0, 10) ?: null], $r->requestId),
                };
            }
        }

        return $out;
    }

    private static function events(array $t): array
    {
        return array_values(array_filter(array_map(fn ($e) => ['status' => trim(($e['eventType'] ?? '').' '.($e['eventDescription'] ?? '')), 'text' => (string) ($e['eventDescription'] ?? ''), 'code' => $e['eventType'] ?? null, 'remarks' => ($e['exceptionDescription'] ?? '') ?: null,
            'location' => implode(', ', array_filter([$e['scanLocation']['city'] ?? null, $e['scanLocation']['countryName'] ?? $e['scanLocation']['countryCode'] ?? null])) ?: null, 'at' => self::ist($e['date'] ?? null), 'canonical' => self::map((string) ($e['eventType'] ?? ''))], $t['scanEvents'] ?? []), fn ($e) => $e['at']));
    }

    public static function map(string $code): string
    {
        return match ($code) {
            'PU' => 'picked_up', 'AR', 'DP', 'IT', 'AF', 'CC' => 'in_transit', 'OD' => 'out_for_delivery', 'DL' => 'delivered', 'DE' => 'ndr', 'CA' => 'cancelled', 'RS' => 'rto_initiated', default => 'info',
        };
    }

    public static function webhookHelp(): string
    {
        return 'Not built for FedEx. Tracking is fetched every 30 minutes.';
    }

    public function verifyWebhook(array $headers, string $body, string $secret): bool
    {
        return false;
    }
}
