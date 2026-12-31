<?php

namespace App\Modules\Connectors\Channels;

use App\Modules\Connectors\ChannelAdapter;
use App\Modules\Connectors\LoginFailed;
use App\Modules\Connectors\ProviderResponse;
use App\Modules\Connectors\Result;
use App\Modules\Connectors\Vault;
use Carbon\CarbonImmutable;

/**
 * Flipkart Marketplace Seller API v3. Only "Self Ship" shipments are read, because Flipkart's own couriers carry all others.
 * One Flipkart shipment becomes one order here, because tracking goes back for each shipment.
 */
final class Flipkart extends ChannelAdapter
{
    private const BASE = 'https://api.flipkart.net';

    public static function code(): string
    {
        return 'flipkart';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'app_id', 'label' => 'Application ID', 'type' => 'text', 'required' => true, 'help' => 'Flipkart Seller API, Manage API access, a self-access application.'],
            ['key' => 'app_secret', 'label' => 'Application secret', 'type' => 'password', 'required' => true],
        ];
    }

    private function token(): string
    {
        $t = Vault::get($this->account, 'oauth_access');
        if (is_string($t)) {
            return $t;
        }
        if ($this->viaApp()) {
            return $this->renewed('Flipkart', function (string $old) {
                $r = $this->http->call('login', 'GET', self::BASE.'/oauth-service/oauth/token', ['secret' => true, 'query' => ['grant_type' => 'refresh_token', 'refresh_token' => $old], 'basic' => [$this->credential('app_id'), $this->credential('app_secret')]]);
                if (! $r->ok() || ! $r->json('access_token')) {
                    throw new LoginFailed('Flipkart did not renew the permission. Connect the account again.', in_array($r->status, [400, 401], true));
                }

                return ['access' => [$r->json('access_token'), (int) $r->json('expires_in', 3600)], 'refresh' => $r->json('refresh_token') ? [$r->json('refresh_token'), 180 * 86400] : null];
            });
        }
        $r = $this->http->call('login', 'GET', self::BASE.'/oauth-service/oauth/token', ['secret' => true, 'query' => ['grant_type' => 'client_credentials', 'scope' => 'Seller_Api'], 'basic' => [$this->credential('app_id'), $this->credential('app_secret')]]);
        if (! $r->ok() || ! $r->json('access_token')) {
            throw new LoginFailed('Flipkart did not accept the login: '.($r->json('error_description') ?? $r->error ?? 'error '.$r->status), in_array($r->status, [400, 401], true));
        }
        Vault::put($this->account, 'oauth_access', $r->json('access_token'), now()->addSeconds(max(60, (int) $r->json('expires_in', 3600) - 600)));

        return $r->json('access_token');
    }

    private function call(string $op, string $method, string $path, array $o = []): ProviderResponse
    {
        return $this->http->call($op, $method, self::BASE.'/sellers'.$path, $o + ['headers' => ['Authorization' => 'Bearer '.$this->token()]]);
    }

    private static function why(ProviderResponse $r): Result
    {
        return $r->failure((string) ($r->json('errors.0.message') ?? $r->json('errorMessage') ?? ''));
    }

    private function filter(string $op, array $filter, int $size = 20): ProviderResponse
    {
        return $this->call($op, 'POST', '/v3/shipments/filter/', ['json' => ['filter' => $filter + ['shipmentTypes' => ['SELF']], 'pagination' => ['pageSize' => $size]]]);
    }

    public function check(): Result
    {
        $r = $this->filter('check', ['type' => 'preDispatch', 'states' => ['APPROVED']], 1);

        return $r->ok() ? Result::ok(['external_account_id' => $this->viaApp() ? null : $this->credential('app_id'), 'name' => 'Flipkart'], $r->requestId) : self::why($r);
    }

    /** Flipkart has no "changed since" filter. Each run reads all open shipments, then the cancellations of the last days. */
    public function changedOrders(?string $cursor, ?string $since): Result
    {
        [$step, $next] = array_pad(explode('|', $cursor ?? 'open|', 2), 2, '');
        if ($next !== '') {
            $path = parse_url($next, PHP_URL_PATH);
            $r = $this->call('orders', 'GET', '/v3'.preg_replace('#^(/sellers)?(/v3)?#', '', (string) $path).'?'.parse_url($next, PHP_URL_QUERY));
        } elseif ($step === 'open') {
            $r = $this->filter('orders', ['type' => 'preDispatch', 'states' => ['APPROVED', 'PACKING_IN_PROGRESS', 'PACKED', 'READY_TO_DISPATCH']]);
        } else {
            $r = $this->filter('cancelled', ['type' => 'cancelled', 'states' => ['CANCELLED'], 'cancellationType' => explode(':', $step)[1], 'cancellationDate' => ['from' => now()->subDays(3)->toIso8601String(), 'to' => now()->toIso8601String()]]);
        }
        if (! $r->ok()) {
            return self::why($r);
        }
        $list = array_values(array_filter($r->json('shipments') ?? [], fn ($s) => ! empty($s['orderItems'])));
        $orders = [];
        if ($list) {
            $d = $this->call('details', 'GET', '/v3/shipments/'.implode(',', array_column($list, 'shipmentId')));
            if (! $d->ok()) {
                return self::why($d);
            }
            $details = collect($d->json('shipments') ?? [])->keyBy('shipmentId');
            $orders = array_map(fn ($s) => self::normalise($s, $details[$s['shipmentId']] ?? []), $list);
        }
        $steps = ['open', 'cancel:buyerCancellation', 'cancel:sellerCancellation', 'cancel:marketplaceCancellation'];
        $page = $r->json('hasMore') ? (string) $r->json('nextPageUrl') : '';
        $after = $page !== '' ? $step : ($steps[array_search($step, $steps, true) + 1] ?? null);

        return Result::ok(['orders' => $orders, 'more' => $after !== null, 'cursor' => $after === null ? 'open|' : "$after|$page"], $r->requestId);
    }

    public function order(string $externalId): Result
    {
        $r = $this->call('order', 'GET', '/v3/shipments', ['query' => ['shipmentIds' => $externalId]]);
        $d = $r->ok() ? $this->call('details', 'GET', '/v3/shipments/'.rawurlencode($externalId)) : $r;
        if (! $d->ok()) {
            return self::why($d);
        }

        return $r->json('shipments.0') ? Result::ok(['order' => self::normalise($r->json('shipments.0'), $d->json('shipments.0') ?? [])], $d->requestId) : Result::refused('not_found', 'Flipkart has no such shipment.', $r->requestId);
    }

    public static function normalise(array $s, array $d): array
    {
        $lines = $s['orderItems'];
        $dead = collect($lines)->every(fn ($i) => $i['status'] === 'CANCELLED');
        $total = collect($lines)->sum(fn ($i) => self::minor(data_get($i, 'priceComponents.totalPrice', 0)));
        // The order documents do not show how the buyer pays; only the notification document names "paymentType".
        $types = collect($lines)->map(fn ($i) => strtoupper((string) ($i['paymentType'] ?? '')))->unique();
        $cod = $types->count() === 1 && in_array($types[0], ['COD', 'CASH_ON_DELIVERY'], true);
        $known = $cod || ($types->count() === 1 && $types[0] !== '');
        $addr = fn (?array $a) => empty($a['addressLine1']) ? null : ['name' => trim(($a['firstName'] ?? '').' '.($a['lastName'] ?? '')) ?: 'Customer', 'phone' => $a['contactNumber'] ?? null, 'line1' => $a['addressLine1'], 'line2' => ($a['addressLine2'] ?? '') ?: null, 'landmark' => ($a['landmark'] ?? '') ?: null,
            'city' => $a['city'] ?? null, 'state' => $a['stateName'] ?? $a['state'] ?? null, 'postal_code' => (string) ($a['pincode'] ?? ''), 'country' => 'IN'];
        $utc = fn (?string $t) => $t ? CarbonImmutable::parse($t, 'Asia/Kolkata')->utc()->toIso8601ZuluString() : null;

        return [
            'external_order_id' => $s['shipmentId'], 'order_number' => $lines[0]['orderId'], 'placed_at' => $utc($lines[0]['orderDate'] ?? null) ?? now()->toIso8601ZuluString(), 'source_updated_at' => $utc($s['updatedAt'] ?? null),
            'source_version' => ($s['updatedAt'] ?? '').'/'.implode(',', array_column($lines, 'status')), 'cancelled_at' => $dead ? ($utc($lines[0]['cancellationDate'] ?? null) ?? now()->toIso8601ZuluString()) : null, 'currency' => 'INR',
            'payment_method' => $cod ? 'cod' : 'prepaid', 'cod_amount_minor' => $cod ? $total : 0, 'payment_status' => $cod ? 'pending' : 'paid', 'total_minor' => $total, 'shipping_minor' => collect($lines)->sum(fn ($i) => self::minor(data_get($i, 'priceComponents.shippingCharge', 0))), 'tags' => ['Self Ship'],
            'shipping_address' => $addr($d['deliveryAddress'] ?? null), 'billing_address' => $addr($d['billingAddress'] ?? null),
            'items' => array_map(fn ($i) => ['external_item_id' => $i['orderItemId'], 'external_product_id' => $i['fsn'] ?? null, 'external_variant_id' => $i['listingId'] ?? null, 'sku' => $i['sku'] ?? null, 'name' => ($i['title'] ?? '') ?: ($i['sku'] ?? 'Item'), 'quantity' => (int) $i['quantity'],
                'cancelled_quantity' => $i['status'] === 'CANCELLED' ? (int) $i['quantity'] : 0, 'unit_price_minor' => self::minor(data_get($i, 'priceComponents.sellingPrice', 0)), 'total_minor' => self::minor(data_get($i, 'priceComponents.totalPrice', 0))], $lines),
            'payment_unsure' => ! $known,
            'hold_reason' => ! empty($s['hold']) ? 'On hold at Flipkart' : ($known ? null : 'Flipkart did not say if this is cash on delivery. Check it in Flipkart, correct the payment, then release.'),
        ];
    }

    public function fulfil(array $f): Result
    {
        $v = $this->call('vendors', 'GET', '/selfship/vendors');
        if (! $v->ok()) {
            return self::why($v);
        }
        $list = $v->json('vendors') ?? $v->json() ?? [];
        $key = fn (string $s) => preg_replace('/[^a-z]/', '', strtolower($s));
        $vendor = collect(is_array($list) ? $list : [])->first(fn ($x) => is_array($x) && $key((string) ($x['name'] ?? '')) !== '' && (str_contains($key($x['name']), $key($f['courier'])) || str_contains($key($f['courier']), $key($x['name']))));
        if (! $vendor) {
            return Result::refused('courier_not_allowed', "Flipkart does not list {$f['courier']} for Self Ship. Enter the tracking number in Flipkart by hand.", $v->requestId);
        }
        $d = $this->call('details', 'GET', '/v3/shipments/'.rawurlencode($f['external_order_id']));
        $from = $d->json('shipments.0.sellerAddress') ?? [];
        if (! $d->ok() || empty($from['addressLine1'])) {
            return $d->ok() ? Result::refused('no_address', 'Flipkart did not send your dispatch address.', $d->requestId) : self::why($d);
        }
        $place = $d->json('shipments.0.locationId');
        $r = $this->call('fulfil', 'POST', '/v3/shipments/selfShip/dispatch', ['json' => ['shipments' => [array_filter(['shipmentId' => $f['external_order_id'], 'locationId' => $place, 'dispatchDate' => now('Asia/Kolkata')->toIso8601String(), 'tentativeDeliveryDate' => now('Asia/Kolkata')->addDays(7)->toIso8601String(),
            'deliveryPartner' => $vendor['name'], 'deliveryPartnerCode' => $vendor['vendorcode'] ?? $vendor['vendorCode'] ?? null, 'trackingId' => $f['awbs'][0] ?? null,
            'invoice' => ['invoiceDate' => now('Asia/Kolkata')->toIso8601String(), 'items' => array_map(fn ($i) => ['orderItemId' => $i['external_item_id'], 'quantity' => $i['quantity']], $f['items'])],
            'dispatchLocation' => ['locationId' => $place, 'address' => array_filter(['address1' => $from['addressLine1'], 'address2' => $from['addressLine2'] ?? null, 'city' => $from['city'] ?? null, 'state' => $from['state'] ?? null, 'pincode' => $from['pincode'] ?? null])]])]]]);
        if (! $r->ok()) {
            return self::why($r);
        }

        return $r->json('shipments.0.processingStatus') === 'SUCCESS' ? Result::ok(['external_ref' => $f['external_order_id']], $r->requestId)
            : Result::refused('flipkart_refused', (string) ($r->json('shipments.0.errorMessage') ?: 'Flipkart did not accept the dispatch.'), $r->requestId);
    }

    public function registerWebhooks(string $url, string $secret): Result
    {
        return Result::unavailable('Flipkart notifications are not used, because their signature does not cover the message.');
    }

    public function verifyWebhook(array $headers, string $body, string $secret): bool
    {
        return false;
    }

    public function parseWebhook(array $headers, array $body): array
    {
        return ['topic' => 'unknown', 'event_id' => null, 'order' => null, 'order_id' => null];
    }

    public static function webhookHelp(): string
    {
        return 'Auxoraship checks Flipkart for open and cancelled shipments every 5 minutes.';
    }
}
