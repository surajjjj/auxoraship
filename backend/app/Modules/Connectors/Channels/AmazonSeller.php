<?php

namespace App\Modules\Connectors\Channels;

use App\Modules\Connectors\ChannelAdapter;
use App\Modules\Connectors\LoginFailed;
use App\Modules\Connectors\ProviderResponse;
use App\Modules\Connectors\Result;
use App\Modules\Connectors\Vault;

/** Amazon marketplace orders that the seller ships (SP-API Orders 2026-01-01). Tracking goes back through confirmShipment in Orders v0. */
final class AmazonSeller extends ChannelAdapter
{
    protected const PER_MINUTE = 40;

    private const INDIA = 'A21TJRUUN4KGV';

    private const DATA = 'BUYER,RECIPIENT,PROCEEDS,FULFILLMENT,PAYMENT';

    public static function code(): string
    {
        return 'amazon_seller';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'client_id', 'label' => 'LWA client ID', 'type' => 'text', 'required' => true, 'help' => 'From your app in the Amazon developer console. Roles: Inventory and Order Tracking, and Direct-to-Consumer Shipping for addresses.'],
            ['key' => 'client_secret', 'label' => 'LWA client secret', 'type' => 'password', 'required' => true],
            ['key' => 'refresh_token', 'label' => 'Refresh token', 'type' => 'password', 'required' => true, 'help' => 'Made when you authorise the app for your seller account.'],
        ];
    }

    private function token(): string
    {
        $t = Vault::get($this->account, 'oauth_access');
        if (is_string($t)) {
            return $t;
        }
        $r = $this->http->call('login', 'POST', 'https://api.amazon.com/auth/o2/token', ['secret' => true, 'form' => ['grant_type' => 'refresh_token', 'refresh_token' => $this->credential('refresh_token'), 'client_id' => $this->credential('client_id'), 'client_secret' => $this->credential('client_secret')]]);
        if (! $r->ok() || ! $r->json('access_token')) {
            throw new LoginFailed('Amazon did not accept the login: '.($r->json('error_description') ?? $r->error ?? 'error '.$r->status), in_array($r->status, [400, 401], true));
        }
        Vault::put($this->account, 'oauth_access', $r->json('access_token'), now()->addSeconds(max(60, (int) $r->json('expires_in', 3600) - 120)));

        return $r->json('access_token');
    }

    private function call(string $op, string $method, string $path, array $o = []): ProviderResponse
    {
        $base = $this->account->environment === 'live' ? 'https://sellingpartnerapi-eu.amazon.com' : 'https://sandbox.sellingpartnerapi-eu.amazon.com';

        return $this->http->call($op, $method, $base.$path, $o + ['headers' => ['x-amz-access-token' => $this->token()]]);
    }

    private static function why(ProviderResponse $r): Result
    {
        return $r->failure((string) $r->json('errors.0.message', ''));
    }

    public function check(): Result
    {
        $r = $this->call('check', 'GET', '/orders/2026-01-01/orders', ['query' => ['marketplaceIds' => self::INDIA, 'lastUpdatedAfter' => now()->subHour()->toIso8601ZuluString(), 'maxResultsPerPage' => 1]]);

        return $r->ok() ? Result::ok(['external_account_id' => $this->credential('selling_partner_id') ?: null, 'name' => 'Amazon.in'], $r->requestId) : self::why($r);
    }

    public function changedOrders(?string $cursor, ?string $since): Result
    {
        [$from, $next, $seen] = array_pad(explode('|', $cursor ?? ($since ?? now()->subDay()->toIso8601ZuluString()).'||'), 3, '');
        $r = $this->call('orders', 'GET', '/orders/2026-01-01/orders', ['query' => array_filter(['marketplaceIds' => self::INDIA, 'lastUpdatedAfter' => $from, 'fulfilledBy' => 'MERCHANT', 'fulfillmentStatuses' => 'UNSHIPPED,PARTIALLY_SHIPPED,CANCELLED',
            'includedData' => self::DATA, 'maxResultsPerPage' => 50, 'paginationToken' => $next ?: null])]);
        if (! $r->ok()) {
            return self::why($r);
        }
        $list = $r->json('orders') ?? [];
        $times = array_filter([$seen ?: $from, ...array_column($list, 'lastUpdatedTime')]);
        usort($times, fn ($a, $b) => strtotime($a) <=> strtotime($b));
        $token = $r->json('pagination.nextToken');

        return Result::ok(['orders' => array_map(self::normalise(...), $list), 'more' => (bool) $token, 'cursor' => $token ? "$from|$token|".end($times) : end($times).'||'], $r->requestId);
    }

    public function order(string $externalId): Result
    {
        $r = $this->call('order', 'GET', '/orders/2026-01-01/orders/'.rawurlencode($externalId), ['query' => ['includedData' => self::DATA]]);

        return $r->ok() && $r->json('order') ? Result::ok(['order' => self::normalise($r->json('order'))], $r->requestId) : ($r->status === 404 ? Result::refused('not_found', 'Amazon has no such order.', $r->requestId) : self::why($r));
    }

    public static function normalise(array $o): array
    {
        $total = self::minor(data_get($o, 'proceeds.grandTotal.amount', 0));
        $cod = collect(data_get($o, 'payment.paymentExecutions', []))->filter(fn ($p) => in_array($p['paymentMethod'] ?? '', ['CashOnDelivery', 'COD'], true))->sum(fn ($p) => self::minor(data_get($p, 'paymentAmount.amount', 0)));
        $cod = min((int) $cod, $total);
        $a = data_get($o, 'recipient.deliveryAddress');
        $of = fn (string $type) => self::minor(data_get(collect(data_get($o, 'proceeds.breakdowns', []))->firstWhere('type', $type), 'subtotal.amount', 0));
        $items = array_map(function ($i) {
            $b = collect(data_get($i, 'proceeds.breakdowns', []));
            $sum = fn (string $t) => self::minor(data_get($b->firstWhere('type', $t), 'subtotal.amount', 0));
            $n = max(1, (int) $i['quantityOrdered']);

            return ['external_item_id' => $i['orderItemId'], 'external_product_id' => data_get($i, 'product.asin'), 'external_variant_id' => data_get($i, 'product.sellerSku'), 'sku' => data_get($i, 'product.sellerSku'), 'name' => data_get($i, 'product.title', 'Item'), 'quantity' => (int) $i['quantityOrdered'],
                'unit_price_minor' => (int) round($sum('ITEM') / $n), 'discount_minor' => abs($sum('DISCOUNT')), 'tax_minor' => $sum('TAX'), 'total_minor' => max(0, $sum('ITEM') - abs($sum('DISCOUNT')))];
        }, array_values(array_filter($o['orderItems'] ?? [], fn ($i) => $i['quantityOrdered'] > 0)));

        return [
            'external_order_id' => $o['orderId'], 'order_number' => $o['orderId'], 'placed_at' => $o['createdTime'], 'source_updated_at' => $o['lastUpdatedTime'], 'source_version' => $o['lastUpdatedTime'],
            'cancelled_at' => data_get($o, 'fulfillment.fulfillmentStatus') === 'CANCELLED' ? $o['lastUpdatedTime'] : null, 'currency' => data_get($o, 'proceeds.grandTotal.currencyCode', 'INR'), 'payment_method' => $cod <= 0 ? 'prepaid' : ($cod < $total ? 'partial_cod' : 'cod'), 'cod_amount_minor' => $cod,
            'payment_status' => $cod ? 'pending' : 'paid', 'subtotal_minor' => $of('ITEM'), 'discount_minor' => abs($of('DISCOUNT')), 'shipping_minor' => $of('SHIPPING'), 'tax_minor' => $of('TAX'), 'total_minor' => $total, 'tags' => array_slice(array_values($o['programs'] ?? []), 0, 10),
            'shipping_address' => $a ? ['name' => ($a['name'] ?? '') ?: (data_get($o, 'buyer.buyerName') ?: 'Customer'), 'phone' => $a['phone'] ?? null, 'email' => data_get($o, 'buyer.buyerEmail'), 'line1' => ($a['addressLine1'] ?? '') ?: '-', 'line2' => implode(', ', array_filter([$a['addressLine2'] ?? null, $a['addressLine3'] ?? null])) ?: null,
                'city' => $a['city'] ?? null, 'state' => IndianStates::name($a['stateOrRegion'] ?? null), 'postal_code' => $a['postalCode'] ?? null, 'country' => $a['countryCode'] ?? 'IN'] : null,
            'items' => $items,
        ];
    }

    public function fulfil(array $f): Result
    {
        // Amazon wants a carrier for each package. "Other" with the name is accepted for every courier.
        $r = $this->call('fulfil', 'POST', '/orders/v0/orders/'.rawurlencode($f['external_order_id']).'/shipmentConfirmation', ['json' => ['marketplaceId' => self::INDIA, 'packageDetail' => ['packageReferenceId' => '1', 'carrierCode' => 'Other', 'carrierName' => $f['courier'],
            'trackingNumber' => $f['awbs'][0] ?? '', 'shipDate' => now()->toIso8601ZuluString(), 'orderItems' => array_map(fn ($i) => ['orderItemId' => $i['external_item_id'], 'quantity' => $i['quantity']], $f['items'])]]]);

        return $r->ok() ? Result::ok(['external_ref' => $f['awbs'][0] ?? ''], $r->requestId) : self::why($r);
    }

    public function registerWebhooks(string $url, string $secret): Result
    {
        return Result::unavailable('Amazon sends notifications only to AWS queues.');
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
        return 'Amazon sends notifications only to AWS queues. Auxoraship checks for changed orders every 5 minutes.';
    }
}
