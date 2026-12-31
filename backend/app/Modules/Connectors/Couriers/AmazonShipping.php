<?php

namespace App\Modules\Connectors\Couriers;

use App\Modules\Connectors\CourierAdapter;
use App\Modules\Connectors\LoginFailed;
use App\Modules\Connectors\Result;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/** Amazon Shipping API v2 for India. Built from Amazon's published shippingV2 model. Works for orders from outside Amazon too. */
final class AmazonShipping extends CourierAdapter
{
    protected const PER_MINUTE = 60;

    public static function code(): string
    {
        return 'amazon_shipping';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'client_id', 'label' => 'LWA client ID', 'type' => 'text', 'required' => true, 'help' => 'From your app in the Amazon developer console (role: Amazon Logistics).'],
            ['key' => 'client_secret', 'label' => 'LWA client secret', 'type' => 'password', 'required' => true],
            ['key' => 'refresh_token', 'label' => 'Refresh token', 'type' => 'password', 'required' => true, 'help' => 'Made when you authorise your app for your Amazon Shipping account.'],
        ];
    }

    public static function services(): array
    {
        // Service IDs are learned from the first price request, because Amazon does not publish the list for India.
        return [['code' => 'STANDARD', 'name' => 'Amazon Shipping (best price)', 'mode' => 'surface', 'cod' => true, 'reverse' => false, 'multi' => false, 'max_weight_g' => null, 'divisor' => 5000]];
    }

    private function call(string $op, string $method, string $path, array $o = [])
    {
        $token = $this->token(function () {
            $r = $this->http->call('login', 'POST', 'https://api.amazon.com/auth/o2/token', ['secret' => true, 'form' => [
                'grant_type' => 'refresh_token', 'refresh_token' => $this->credential('refresh_token'), 'client_id' => $this->credential('client_id'), 'client_secret' => $this->credential('client_secret'),
            ]]);
            if (! $r->ok() || ! $r->json('access_token')) {
                throw new LoginFailed('Amazon did not accept the login: '.($r->json('error_description') ?? $r->error ?? 'error '.$r->status), in_array($r->status, [400, 401], true));
            }

            return [$r->json('access_token'), (int) $r->json('expires_in', 3600)];
        });
        $base = $this->live() ? 'https://sellingpartnerapi-eu.amazon.com' : 'https://sandbox.sellingpartnerapi-eu.amazon.com';

        return $this->http->call($op, $method, $base.'/shipping/v2'.$path, ['headers' => ($o['headers'] ?? []) + ['x-amz-access-token' => $token, 'x-amzn-shipping-business-id' => 'AmazonShipping_IN']] + $o);
    }

    public function check(): Result
    {
        // The access points call reads public pickup points and books nothing.
        $r = $this->call('check', 'GET', '/accessPoints', ['query' => ['accessPointTypes' => 'HELIX', 'countryCode' => 'IN', 'postalCode' => '560001']]);

        // A 400 about the parameters still proves that the login and role were accepted.
        return $r->ok() || $r->status === 400 ? Result::ok(['external_account_id' => $this->credential('selling_partner_id') ?: null], $r->requestId) : $r->failure((string) $r->json('errors.0.message', ''));
    }

    private function address(array $a): array
    {
        return array_filter(['name' => mb_substr($a['name'], 0, 50), 'addressLine1' => mb_substr($a['line1'], 0, 60), 'addressLine2' => mb_substr(mb_substr($a['line1'], 60).' '.($a['line2'] ?? ''), 0, 60) ?: null,
            'city' => $a['city'], 'stateOrRegion' => $a['state'], 'postalCode' => $a['postal_code'], 'countryCode' => 'IN', 'phoneNumber' => Phone::local($a['phone'] ?? null), 'email' => $a['email'] ?? null], fn ($v) => trim((string) $v) !== '');
    }

    private function rateBody(array $s): array
    {
        $items = array_map(fn ($i) => array_filter(['itemValue' => ['value' => self::rupees($i['price_minor']), 'unit' => 'INR'], 'description' => mb_substr($i['name'], 0, 100), 'itemIdentifier' => $i['sku'], 'quantity' => $i['quantity'],
            'weight' => ['unit' => 'GRAM', 'value' => max(1, $i['weight_g'] ?? 100)]], fn ($v) => $v !== null), $s['items']);
        $p = $s['packages'][0];

        return array_filter([
            'shipTo' => $this->address($s['to']), 'shipFrom' => $this->address($s['from']), 'returnTo' => $this->address($s['return_to']),
            'packages' => [['packageClientReferenceId' => $s['reference'], 'dimensions' => ['length' => $p['length_mm'] / 10, 'width' => $p['width_mm'] / 10, 'height' => $p['height_mm'] / 10, 'unit' => 'CENTIMETER'],
                'weight' => ['unit' => 'GRAM', 'value' => $p['weight_g']], 'insuredValue' => ['value' => self::rupees($s['value_minor']), 'unit' => 'INR'], 'items' => $items]],
            'valueAddedServices' => $s['payment_method'] === 'cod' ? ['collectOnDelivery' => ['amount' => ['value' => self::rupees($s['cod_minor']), 'unit' => 'INR']]] : null,
            'taxDetails' => $s['gstin'] ? [['taxType' => 'GST', 'taxRegistrationNumber' => $s['gstin']]] : null,
            'channelDetails' => ['channelType' => 'EXTERNAL'],
        ]);
    }

    public function rates(array $q): Result
    {
        if ($q['direction'] === 'reverse') {
            return Result::unavailable('Returns through Amazon Shipping are not built yet.');
        }
        if (empty($q['shipment'])) {
            return Result::refused('address_needed', 'Amazon gives a price only for a full address. Compare from an order.');
        }
        $r = $this->call('rates', 'POST', '/shipments/rates', ['json' => $this->rateBody($q['shipment'])]);
        if (! $r->ok()) {
            return $r->failure((string) $r->json('errors.0.message', ''));
        }
        $rates = collect($r->json('payload.rates', []))->sortBy('totalCharge.value')->values();
        if ($rates->isEmpty()) {
            $why = collect($r->json('payload.ineligibleRates', []))->pluck('ineligibilityReasons')->flatten(1)->pluck('message')->filter()->unique()->implode(' ');

            return Result::ok(['quotes' => [['service_code' => 'STANDARD', 'status' => 'not_serviceable', 'error' => $why ?: 'Amazon Shipping does not serve this shipment.']]]);
        }
        $x = $rates[0];
        $end = data_get($x, 'promise.deliveryWindow.end');

        return Result::ok(['quotes' => [['service_code' => 'STANDARD', 'status' => 'quoted', 'freight_minor' => self::minor($x['totalCharge']['value']), 'cod_minor' => 0, 'surcharge_minor' => 0, 'tax_minor' => 0,
            'total_minor' => self::minor($x['totalCharge']['value']), 'eta_days' => $end ? (int) max(1, ceil(now()->diffInDays(CarbonImmutable::parse($end), false))) : null, 'ref' => $x['serviceName']]]]);
    }

    public function book(array $s): Result
    {
        if (count($s['packages']) > 1) {
            return Result::refused('single_box_only', 'Multi-box booking with Amazon Shipping is not built. Make one shipment for each box.');
        }
        // A price from Amazon can be used for only a few minutes, so a new one is taken right before booking.
        $r = $this->call('rates', 'POST', '/shipments/rates', ['json' => $this->rateBody($s)]);
        if (! $r->ok()) {
            return Result::refused('no_rate', 'Amazon did not give a price, so nothing was booked. '.($r->json('errors.0.message') ?? $r->error ?? ''), $r->requestId);
        }
        $rate = collect($r->json('payload.rates', []))->sortBy('totalCharge.value')->first();
        if (! $rate) {
            return Result::refused('not_serviceable', 'Amazon Shipping does not serve this shipment.', $r->requestId);
        }
        $now = self::minor($rate['totalCharge']['value']);
        if ($s['quoted_minor'] && $now > $s['quoted_minor'] * 1.05 + 100) {
            return Result::refused('price_changed', sprintf('The price rose from ₹%.2f to ₹%.2f, so nothing was booked. Compare again.', $s['quoted_minor'] / 100, $now / 100), $r->requestId);
        }
        if (! empty($rate['requiresAdditionalInputs'])) {
            return Result::refused('extra_input', 'Amazon asks for extra details for this shipment. Book it in the Amazon Shipping panel.', $r->requestId);
        }
        $spec = collect($rate['supportedDocumentSpecifications'] ?? [])->sortBy(fn ($d) => ['PDF' => 0, 'PNG' => 1][$d['format']] ?? 2)->first();
        $opt = $spec['printOptions'][0] ?? [];
        $body = ['requestToken' => $r->json('payload.requestToken'), 'rateId' => $rate['rateId'], 'requestedDocumentSpecification' => array_filter([
            'format' => $spec['format'] ?? 'PDF', 'size' => $spec['size'] ?? ['width' => 4, 'length' => 6, 'unit' => 'INCH'], 'dpi' => $opt['supportedDPIs'][0] ?? null, 'pageLayout' => $opt['supportedPageLayouts'][0] ?? null,
            'requestedDocumentTypes' => ['LABEL']], fn ($v) => $v !== null) + ['needFileJoining' => false]];
        if ($s['payment_method'] === 'cod') {
            $vas = collect($rate['availableValueAddedServiceGroups'] ?? [])->pluck('valueAddedServices')->flatten(1)->first(fn ($v) => stripos(($v['id'] ?? '').($v['name'] ?? ''), 'collect') !== false || strtoupper($v['id'] ?? '') === 'COD');
            if ($vas) {
                $body['requestedValueAddedServices'] = [['id' => $vas['id']]];
            }
        }
        Cache::put('amazon:'.$s['reference'], $body, 540);

        return $this->purchase($s['reference'], $body);
    }

    private function purchase(string $reference, array $body): Result
    {
        $r = $this->call('book', 'POST', '/shipments', ['json' => $body, 'headers' => ['x-amzn-IdempotencyKey' => $reference]]);
        $d = $r->json('payload.packageDocumentDetails.0');
        if ($r->ok() && ! empty($d['trackingId'])) {
            $label = collect($d['packageDocuments'] ?? [])->firstWhere('type', 'LABEL');
            $file = $label ? FileFetch::accept((string) base64_decode($label['contents']), $r->requestId) : null;

            return Result::ok(['awbs' => [$d['trackingId']], 'provider_ref' => $r->json('payload.shipmentId'), 'promised_on' => substr((string) $r->json('payload.promise.deliveryWindow.end'), 0, 10) ?: null,
                'label' => $file?->isOk() ? $file->data : null], $r->requestId);
        }

        return $r->ok() ? Result::unknown('Amazon accepted the request but sent no tracking number.', $r->requestId) : $r->failure((string) $r->json('errors.0.message', ''));
    }

    public function resolve(array $s, \DateTimeInterface $attemptedAt): Result
    {
        // Amazon returns the first answer again for the same idempotency key, so repeating the exact request cannot book twice.
        $body = Cache::get('amazon:'.$s['reference']);

        return $body ? $this->purchase($s['reference'], $body) : Result::unavailable('Amazon has no lookup by our number. Look for it in the Amazon Shipping panel.');
    }

    public function label(string $awb, ?string $providerRef): Result
    {
        return Result::unavailable('Amazon sends the label with the booking. Auxoraship keeps that copy.');
    }

    public function cancel(string $awb, ?string $providerRef, bool $reverse = false): Result
    {
        if (! $providerRef) {
            return Result::refused('no_reference', 'The Amazon shipment ID is missing. Cancel it in the Amazon Shipping panel.');
        }
        $r = $this->call('cancel', 'PUT', '/shipments/'.rawurlencode($providerRef).'/cancel');

        return $r->ok() ? Result::ok([], $r->requestId) : $r->failure((string) $r->json('errors.0.message', ''));
    }

    public function track(string $awb): Result
    {
        $r = $this->call('track', 'GET', '/tracking', ['query' => ['trackingId' => $awb, 'carrierId' => 'ATS']]);
        if (! $r->ok()) {
            return $r->failure((string) $r->json('errors.0.message', ''));
        }
        $returning = false;
        $events = [];
        foreach (collect($r->json('payload.eventHistory', []))->sortBy('eventTime') as $e) {
            $code = (string) ($e['eventCode'] ?? '');
            $canonical = match ($code) {
                'PickupDone' => 'picked_up', 'Departed', 'ArrivedAtCarrierFacility', 'RecipientRequestedAlternateDeliveryTiming', 'AvailableForPickup' => $returning ? 'rto_in_transit' : 'in_transit',
                'OutForDelivery' => $returning ? 'rto_in_transit' : 'out_for_delivery', 'Delivered' => $returning ? 'rto_delivered' : 'delivered',
                'DeliveryAttempted' => $returning ? 'rto_in_transit' : 'ndr', 'Rejected', 'Undeliverable', 'ReturnInitiated' => 'rto_initiated', 'Lost' => 'lost', 'PickupCancelled' => 'cancelled', default => 'info',
            };
            $returning = $returning || $canonical === 'rto_initiated';
            $events[] = ['status' => $code, 'text' => trim(preg_replace('/(?<!^)([A-Z])/', ' $1', $code)), 'code' => $code, 'canonical' => $canonical, 'remarks' => null,
                'location' => implode(', ', array_filter([data_get($e, 'location.city'), data_get($e, 'location.stateOrRegion')])) ?: null, 'at' => isset($e['eventTime']) ? CarbonImmutable::parse($e['eventTime'])->utc()->toIso8601ZuluString() : null];
        }

        return Result::ok(['events' => $events, 'promised_on' => substr((string) $r->json('payload.promisedDeliveryDate'), 0, 10) ?: null], $r->requestId);
    }

    public function ndr(string $awb, string $action, array $data): Result
    {
        $body = match ($action) {
            'reattempt' => ['ndrAction' => 'REATTEMPT', 'ndrRequestData' => ['additionalAddressNotes' => mb_substr($data['note'] ?? 'Please try again', 0, 200)]],
            'update_address' => ['ndrAction' => 'REATTEMPT', 'ndrRequestData' => ['additionalAddressNotes' => mb_substr($data['address'] ?? '', 0, 200)]],
            'reschedule' => ['ndrAction' => 'RESCHEDULE', 'ndrRequestData' => ['rescheduleDate' => CarbonImmutable::parse($data['date'], 'Asia/Kolkata')->utc()->toIso8601ZuluString()]],
            'return_to_origin' => ['ndrAction' => 'RTO'],
            default => null,
        };
        if (! $body) {
            return Result::unavailable('Amazon Shipping does not document a phone change.');
        }
        $r = $this->call('ndr', 'POST', '/ndrFeedback', ['json' => ['trackingId' => $awb] + $body]);

        return $r->ok() ? Result::ok([], $r->requestId) : $r->failure((string) $r->json('errors.0.message', ''));
    }

    public static function webhookHelp(): string
    {
        return 'Ask Amazon Shipping support to turn on push notifications to this URL. Each call only tells us which AWB changed; the status is then read from the Amazon tracking API.';
    }
}
