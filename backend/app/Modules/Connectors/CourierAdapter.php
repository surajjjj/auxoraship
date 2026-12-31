<?php

namespace App\Modules\Connectors;

use App\Models\IntegrationAccount;
use Carbon\CarbonImmutable;

/**
 * One class per courier. The defaults answer "not available", so a courier never appears to do something it cannot.
 *
 * Shipment payload used by book(), bookReturn() and resolve():
 *   reference, service_code, payment_method (prepaid|cod), cod_minor, value_minor, tax_minor, currency, invoice_number, invoice_date, eway_bill,
 *   gstin, from, to, return_to: {name, phone, email, line1, line2, city, state, postal_code, country, location_id}
 *   packages: [{weight_g, length_mm, width_mm, height_mm}], items: [{name, sku, quantity, price_minor, tax_minor, hsn, weight_g, origin_country, customs_description}], quoted_minor, provider_ref
 *   customs (only abroad): {purpose, terms, description, iec, lut, company}
 */
abstract class CourierAdapter
{
    protected ProviderHttp $http;

    public function __construct(protected readonly IntegrationAccount $account)
    {
        $this->http = new ProviderHttp($account, static::PER_MINUTE, static::CHECK_URL);
    }

    protected const PER_MINUTE = 120;

    protected const CHECK_URL = false;

    abstract public static function code(): string;

    /** Fields the person fills in. Types: text, password, select, textarea. */
    abstract public static function fields(): array;

    /** Services to create when the account is connected: [{code, name, mode, cod, reverse, multi, max_weight_g, divisor}]. */
    abstract public static function services(): array;

    /** Services that differ for each account, such as the couriers inside an aggregator. Read after every good login test. */
    public function accountServices(): ?Result
    {
        return null;
    }

    /** A real call that proves the login works and books nothing. */
    abstract public function check(): Result;

    /**
     * Live prices for each service. data.quotes: [{service_code, status: quoted|not_serviceable|error, freight_minor, cod_minor, surcharge_minor,
     * tax_minor, total_minor, eta_days, chargeable_g, zone, error, ref}]
     */
    public function rates(array $q): Result
    {
        return Result::unavailable('This courier does not document a price API. Add your contract as a rate card.');
    }

    /** data: {serviceable, prepaid, cod, pickup, eta_days} */
    public function serviceability(string $from, string $to, string $direction): Result
    {
        return Result::unavailable('This courier does not document a pincode check.');
    }

    /** data: {awbs: [..one per package..], provider_ref, chargeable_g?, promised_on?, label?: {content, mime}} */
    abstract public function book(array $s): Result;

    public function bookReturn(array $s): Result
    {
        return Result::unavailable('This courier does not document return pickups by API.');
    }

    /** Finds out what happened to a booking without a clear answer. ok = it exists, refused(not_booked) = it certainly does not. */
    public function resolve(array $s, \DateTimeInterface $attemptedAt): Result
    {
        return Result::unavailable('This courier has no way to look up a booking by our number. Check in the courier panel.');
    }

    /** data: {content, mime} */
    public function label(string $awb, ?string $providerRef): Result
    {
        return Result::unavailable('This courier does not document a label API. Auxoraship prints its own label with the courier barcode.');
    }

    /**
     * Gets date, slot_start, slot_end, location_id, packages, weight_g, warehouse and shipments: [{awb, ref, service_code, payment_method}].
     * data: {pickup_id}
     */
    public function pickup(array $p): Result
    {
        return Result::unavailable('This courier does not document a pickup request API. Ask for the pickup in the courier panel.');
    }

    public function manifest(array $awbs): Result
    {
        return Result::unavailable('This courier does not document a manifest API. Auxoraship prints its own manifest.');
    }

    abstract public function cancel(string $awb, ?string $providerRef, bool $reverse = false): Result;

    /** data: {events: [{status, text, canonical, code, location, remarks, at}], promised_on} */
    abstract public function track(string $awb): Result;

    /** @return array<string, Result> one result for each AWB */
    public function trackMany(array $awbs): array
    {
        $out = [];
        foreach ($awbs as $a) {
            $out[$a] = $this->track($a);
        }

        return $out;
    }

    /** $action: reattempt, reschedule, update_address, update_phone, return_to_origin */
    public function ndr(string $awb, string $action, array $data): Result
    {
        return Result::unavailable('This courier does not document failed-delivery actions by API. Use the courier panel.');
    }

    /** data: {location_id} */
    public function registerWarehouse(array $w): Result
    {
        return Result::ok(['location_id' => $w['code']]);
    }

    /** Whether the warehouse must be registered with the courier before booking. */
    public static function needsWarehouse(): bool
    {
        return false;
    }

    /** data: {balance_minor} */
    public function wallet(): Result
    {
        return Result::unavailable('This courier does not document a wallet balance API.');
    }

    /** How the courier proves a webhook is its own: hmac_sha256 or shared_header. */
    public static function webhookVerification(): string
    {
        return 'shared_header';
    }

    public function verifyWebhook(array $headers, string $body, string $secret): bool
    {
        $given = $headers['authorization'][0] ?? $headers['x-api-key'][0] ?? $headers['x-webhook-token'][0] ?? '';

        return hash_equals($secret, (string) preg_replace('/^(Bearer|Token)\s+/i', '', $given));
    }

    /**
     * Reads a webhook. Returns AWB => events, or AWB => null when the payload is not documented: the AWB is then only a hint
     * and the status is fetched from the courier's own tracking API.
     *
     * @return array<string, ?list<array>>
     */
    public function parseWebhook(array $body): array
    {
        $found = [];
        array_walk_recursive($body, function ($v, $k) use (&$found) {
            if (is_scalar($v) && preg_match('/^(awb|awb_number|awbno|waybill|wbn|tracking_?id|trackingId)$/i', (string) $k) && preg_match('/^[A-Za-z0-9-]{6,40}$/', (string) $v)) {
                $found[(string) $v] = null;
            }
        });

        return $found;
    }

    /** What to tell the person about switching on webhooks. */
    public static function webhookHelp(): string
    {
        return 'Give this URL and secret to your courier account manager. Until then, tracking is fetched every 30 minutes.';
    }

    protected function credential(string $key): string
    {
        $c = Vault::get($this->account, 'api_key');

        return (string) ($c[$key] ?? '');
    }

    protected function live(): bool
    {
        return $this->account->environment === 'live';
    }

    /** Keeps one access token until shortly before it expires. */
    protected function token(\Closure $fetch): string
    {
        $t = Vault::get($this->account, 'oauth_access');
        if (is_string($t)) {
            return $t;
        }
        [$token, $seconds] = $fetch();
        Vault::put($this->account, 'oauth_access', $token, now()->addSeconds(max(60, $seconds - 120)));

        return $token;
    }

    protected static function minor(mixed $rupees): int
    {
        return (int) round(((float) $rupees) * 100);
    }

    protected static function rupees(int $minor): float
    {
        return round($minor / 100, 2);
    }

    protected static function weight(array $s): int
    {
        return array_sum(array_column($s['packages'], 'weight_g'));
    }

    protected static function line(array $a): string
    {
        return trim(implode(', ', array_filter([$a['line1'], $a['line2'] ?? null])));
    }

    protected static function ist(?string $t): ?string
    {
        try {
            return $t ? CarbonImmutable::parse($t, 'Asia/Kolkata')->utc()->toIso8601ZuluString() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
