<?php

namespace App\Modules\Connectors\Channels;

use App\Modules\Connectors\ChannelAdapter;
use App\Modules\Connectors\LoginFailed;
use App\Modules\Connectors\ProviderResponse;
use App\Modules\Connectors\Result;
use App\Modules\Connectors\Vault;

/** Shopify Admin GraphQL. Works with an app from the Dev Dashboard (client ID and secret) or an older custom app token. */
final class Shopify extends ChannelAdapter
{
    private const ORDER = 'id legacyResourceId name createdAt updatedAt cancelledAt displayFinancialStatus currencyCode taxesIncluded email phone tags note paymentGatewayNames
        subtotalPriceSet { shopMoney { amount } } totalDiscountsSet { shopMoney { amount } } totalShippingPriceSet { shopMoney { amount } } totalTaxSet { shopMoney { amount } }
        currentTotalPriceSet { shopMoney { amount } } totalOutstandingSet { shopMoney { amount } }
        shippingAddress { name phone address1 address2 city province zip countryCodeV2 } billingAddress { name phone address1 address2 city province zip countryCodeV2 }
        lineItems(first: 100) { nodes { id name sku quantity currentQuantity requiresShipping originalUnitPriceSet { shopMoney { amount } } discountedTotalSet { shopMoney { amount } }
        taxLines { ratePercentage priceSet { shopMoney { amount } } } product { id } variant { id } } }';

    public static function code(): string
    {
        return 'shopify';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'shop', 'label' => 'Store address', 'type' => 'text', 'required' => true, 'help' => 'For example your-store.myshopify.com'],
            ['key' => 'client_id', 'label' => 'Client ID', 'type' => 'text', 'required' => false, 'help' => 'Shopify Dev Dashboard, your app, Settings. Leave empty if you use an access token.'],
            ['key' => 'client_secret', 'label' => 'Client secret', 'type' => 'password', 'required' => true, 'help' => 'Also proves that webhooks really come from Shopify.'],
            ['key' => 'access_token', 'label' => 'Admin API access token', 'type' => 'password', 'required' => false, 'help' => 'Only for an older custom app (starts with shpat_).'],
        ];
    }

    private function shop(): string
    {
        $s = strtolower(preg_replace('#^https?://|/.*$#', '', trim($this->credential('shop'))));
        if (! preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $s)) {
            throw new LoginFailed('The store address must look like your-store.myshopify.com.', true);
        }

        return $s;
    }

    private function token(): string
    {
        if ($t = $this->credential('access_token')) {
            return $t;
        }
        $t = Vault::get($this->account, 'oauth_access');
        if (is_string($t)) {
            return $t;
        }
        if ($this->viaApp()) {
            return $this->renewed('Shopify', function (string $old) {
                $r = $this->http->call('login', 'POST', "https://{$this->shop()}/admin/oauth/access_token", ['secret' => true, 'form' => ['grant_type' => 'refresh_token', 'refresh_token' => $old, 'client_id' => $this->credential('client_id'), 'client_secret' => $this->credential('client_secret')]]);
                if (! $r->ok() || ! $r->json('access_token')) {
                    throw new LoginFailed('Shopify did not renew the permission. Connect the store again.', in_array($r->status, [400, 401, 403, 404], true));
                }

                return ['access' => [$r->json('access_token'), (int) $r->json('expires_in', 3600)], 'refresh' => $r->json('refresh_token') ? [$r->json('refresh_token'), (int) $r->json('refresh_token_expires_in', 7776000)] : null];
            });
        }
        $r = $this->http->call('login', 'POST', "https://{$this->shop()}/admin/oauth/access_token", ['secret' => true, 'form' => ['grant_type' => 'client_credentials', 'client_id' => $this->credential('client_id'), 'client_secret' => $this->credential('client_secret')]]);
        if (! $r->ok() || ! $r->json('access_token')) {
            throw new LoginFailed('Shopify did not accept the login. Check that the app is installed on this store.', in_array($r->status, [400, 401, 403, 404], true));
        }
        Vault::put($this->account, 'oauth_access', $r->json('access_token'), now()->addSeconds(max(60, (int) $r->json('expires_in', 3600) - 300)));

        return $r->json('access_token');
    }

    private function gql(string $op, string $query, array $vars = []): ProviderResponse
    {
        return $this->http->call($op, 'POST', "https://{$this->shop()}/admin/api/".config('auxoraship.shopify_version').'/graphql.json', [
            'headers' => ['X-Shopify-Access-Token' => $this->token()], 'json' => ['query' => $query, 'variables' => (object) $vars]]);
    }

    private static function errors(ProviderResponse $r): ?Result
    {
        if (! $r->ok()) {
            return $r->failure();
        }
        $e = $r->json('errors');

        return $e ? Result::refused('shopify_error', is_string($e) ? $e : collect($e)->pluck('message')->implode(' '), $r->requestId) : null;
    }

    public function check(): Result
    {
        $r = $this->gql('check', '{ shop { name myshopifyDomain } currentAppInstallation { accessScopes { handle } } }');
        if ($bad = self::errors($r)) {
            return $bad;
        }
        $have = array_column($r->json('data.currentAppInstallation.accessScopes', []), 'handle');
        $missing = array_filter(['read_orders', 'write_merchant_managed_fulfillment_orders'], fn ($s) => ! in_array($s, $have, true) && ! in_array(str_replace('read_', 'write_', $s), $have, true));
        if ($missing) {
            return Result::refused('missing_scopes', 'Give the Shopify app these permissions: '.implode(', ', $missing).'.', $r->requestId);
        }

        return Result::ok(['external_account_id' => $r->json('data.shop.myshopifyDomain'), 'name' => $r->json('data.shop.name')], $r->requestId);
    }

    public function changedOrders(?string $cursor, ?string $since): Result
    {
        // The cursor is "updated_at|page". A page is kept only while one window is being read.
        [$from, $after] = array_pad(explode('|', $cursor ?? (($since ?? now()->subDay()->toIso8601ZuluString()).'|')), 2, '');
        $r = $this->gql('orders', 'query($q: String!, $after: String) { orders(first: 25, after: $after, sortKey: UPDATED_AT, query: $q) { pageInfo { hasNextPage endCursor } nodes { '.self::ORDER.' } } }',
            ['q' => "updated_at:>='$from'", 'after' => $after ?: null]);
        if ($bad = self::errors($r)) {
            return $bad;
        }
        $nodes = $r->json('data.orders.nodes', []);
        $more = (bool) $r->json('data.orders.pageInfo.hasNextPage');
        $last = $nodes ? end($nodes)['updatedAt'] : $from;

        return Result::ok(['orders' => array_map(self::normalise(...), $nodes), 'more' => $more, 'cursor' => $more ? $from.'|'.$r->json('data.orders.pageInfo.endCursor') : $last.'|'], $r->requestId);
    }

    public function order(string $externalId): Result
    {
        $r = $this->gql('order', 'query($id: ID!) { order(id: $id) { '.self::ORDER.' } }', ['id' => "gid://shopify/Order/$externalId"]);
        if ($bad = self::errors($r)) {
            return $bad;
        }

        return $r->json('data.order') ? Result::ok(['order' => self::normalise($r->json('data.order'))], $r->requestId) : Result::refused('not_found', 'Shopify has no such order, or it is older than the app may read.', $r->requestId);
    }

    public static function normalise(array $o): array
    {
        $m = fn (string $k) => self::minor(data_get($o, "$k.shopMoney.amount", 0));
        $id = fn (?string $gid) => $gid ? substr(strrchr($gid, '/'), 1) : null;
        $total = $m('currentTotalPriceSet');
        $due = $m('totalOutstandingSet');
        $cod = $due > 0 && in_array($o['displayFinancialStatus'], ['PENDING', 'PARTIALLY_PAID', 'AUTHORIZED', null], true);
        $addr = fn (?array $a) => $a ? ['name' => $a['name'] ?: 'Customer', 'phone' => $a['phone'] ?: $o['phone'], 'email' => $o['email'], 'line1' => $a['address1'] ?: '-', 'line2' => $a['address2'], 'city' => $a['city'], 'state' => $a['province'],
            'postal_code' => preg_replace('/\s+/', '', (string) $a['zip']), 'country' => $a['countryCodeV2'] ?: 'IN'] : null;

        return [
            'external_order_id' => (string) $o['legacyResourceId'], 'order_number' => $o['name'], 'placed_at' => $o['createdAt'], 'source_updated_at' => $o['updatedAt'], 'source_version' => $o['updatedAt'], 'cancelled_at' => $o['cancelledAt'],
            'currency' => $o['currencyCode'], 'payment_method' => ! $cod ? 'prepaid' : ($due < $total ? 'partial_cod' : 'cod'), 'cod_amount_minor' => $cod ? min($due, $total) : 0,
            'payment_status' => match ($o['displayFinancialStatus']) {
                'PAID' => 'paid', 'PARTIALLY_PAID' => 'partially_paid', 'REFUNDED', 'PARTIALLY_REFUNDED' => 'refunded', default => 'pending'
            },
            'subtotal_minor' => $m('subtotalPriceSet'), 'discount_minor' => $m('totalDiscountsSet'), 'shipping_minor' => $m('totalShippingPriceSet'), 'tax_minor' => $m('totalTaxSet'), 'total_minor' => $total,
            'tags' => $o['tags'] ?? [], 'notes' => $o['note'], 'shipping_address' => $addr($o['shippingAddress'] ?? $o['billingAddress']), 'billing_address' => $addr($o['billingAddress']),
            'items' => array_values(array_map(fn ($i) => [
                'external_item_id' => $id($i['id']), 'external_product_id' => $id(data_get($i, 'product.id')), 'external_variant_id' => $id(data_get($i, 'variant.id')), 'sku' => $i['sku'] ?: null, 'name' => $i['name'], 'quantity' => $i['quantity'],
                'cancelled_quantity' => max(0, $i['quantity'] - $i['currentQuantity']), 'unit_price_minor' => self::minor(data_get($i, 'originalUnitPriceSet.shopMoney.amount')), 'total_minor' => self::minor(data_get($i, 'discountedTotalSet.shopMoney.amount')),
                'discount_minor' => max(0, self::minor(data_get($i, 'originalUnitPriceSet.shopMoney.amount')) * $i['quantity'] - self::minor(data_get($i, 'discountedTotalSet.shopMoney.amount'))),
                'tax_minor' => array_sum(array_map(fn ($t) => self::minor(data_get($t, 'priceSet.shopMoney.amount')), $i['taxLines'] ?? [])),
            ], array_filter($o['lineItems']['nodes'] ?? [], fn ($i) => $i['quantity'] > 0 && ($i['requiresShipping'] ?? true)))),
        ];
    }

    public function fulfil(array $f): Result
    {
        $r = $this->gql('fulfillment_orders', 'query($id: ID!) { order(id: $id) { fulfillmentOrders(first: 20) { nodes { id status lineItems(first: 100) { nodes { id remainingQuantity lineItem { id } } } } } } }', ['id' => 'gid://shopify/Order/'.$f['external_order_id']]);
        if ($bad = self::errors($r)) {
            return $bad;
        }
        $left = collect($f['items'])->pluck('quantity', 'external_item_id')->all();
        $by = [];
        foreach ($r->json('data.order.fulfillmentOrders.nodes', []) as $fo) {
            if (! in_array($fo['status'], ['OPEN', 'IN_PROGRESS', 'SCHEDULED'], true)) {
                continue;
            }
            $lines = [];
            foreach ($fo['lineItems']['nodes'] as $l) {
                $item = substr(strrchr($l['lineItem']['id'], '/'), 1);
                $n = min($left[$item] ?? 0, $l['remainingQuantity']);
                if ($n > 0) {
                    $lines[] = ['id' => $l['id'], 'quantity' => $n];
                    $left[$item] -= $n;
                }
            }
            if ($lines) {
                $by[] = ['fulfillmentOrderId' => $fo['id'], 'fulfillmentOrderLineItems' => $lines];
            }
        }
        if (! $by) {
            return Result::refused('nothing_to_fulfil', 'Shopify shows these items as already fulfilled.', $r->requestId);
        }
        $tracking = array_filter(['company' => $f['courier'], 'numbers' => $f['awbs'], 'urls' => $f['tracking_url'] ? array_fill(0, count($f['awbs']), $f['tracking_url']) : null]);
        $r = $this->gql('fulfil', 'mutation($f: FulfillmentInput!) { fulfillmentCreate(fulfillment: $f) { fulfillment { id } userErrors { message } } }', ['f' => ['lineItemsByFulfillmentOrder' => $by, 'trackingInfo' => $tracking, 'notifyCustomer' => true]]);
        if ($bad = self::errors($r)) {
            return $bad;
        }
        $e = $r->json('data.fulfillmentCreate.userErrors', []);

        return $e ? Result::refused('shopify_error', implode(' ', array_column($e, 'message')), $r->requestId) : Result::ok(['external_ref' => $r->json('data.fulfillmentCreate.fulfillment.id')], $r->requestId);
    }

    public function registerWebhooks(string $url, string $secret): Result
    {
        $ids = [];
        foreach (['ORDERS_CREATE', 'ORDERS_UPDATED', 'ORDERS_CANCELLED'] as $topic) {
            $r = $this->gql('webhooks', 'mutation($t: WebhookSubscriptionTopic!, $w: WebhookSubscriptionInput!) { webhookSubscriptionCreate(topic: $t, webhookSubscription: $w) { webhookSubscription { id } userErrors { message } } }', ['t' => $topic, 'w' => ['uri' => $url]]);
            if ($bad = self::errors($r)) {
                return $bad;
            }
            $e = implode(' ', array_column($r->json('data.webhookSubscriptionCreate.userErrors', []), 'message'));
            if ($e && ! str_contains($e, 'already been taken')) {
                return Result::refused('webhook_refused', $e, $r->requestId);
            }
            $ids[] = $r->json('data.webhookSubscriptionCreate.webhookSubscription.id');
        }

        return Result::ok(['ids' => array_filter($ids)]);
    }

    public function verifyWebhook(array $headers, string $body, string $secret): bool
    {
        return hash_equals(base64_encode(hash_hmac('sha256', $body, $this->credential('client_secret'), true)), $headers['x-shopify-hmac-sha256'][0] ?? '');
    }

    public function parseWebhook(array $headers, array $body): array
    {
        // The webhook is only a signal. The order is read again, so an old webhook can never overwrite a newer order.
        return ['topic' => $headers['x-shopify-topic'][0] ?? 'orders/updated', 'event_id' => $headers['x-shopify-event-id'][0] ?? $headers['x-shopify-webhook-id'][0] ?? null, 'order' => null, 'order_id' => isset($body['id']) ? (string) $body['id'] : null];
    }
}
