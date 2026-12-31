<?php

namespace App\Modules\Connectors\Channels;

use App\Modules\Connectors\ChannelAdapter;
use App\Modules\Connectors\ProviderResponse;
use App\Modules\Connectors\Result;
use Carbon\CarbonImmutable;

/** BigCommerce Orders API v2. Addresses and products are separate calls for each order. */
final class BigCommerce extends ChannelAdapter
{
    protected const PER_MINUTE = 300;

    private const PAGE = 20;

    public static function code(): string
    {
        return 'bigcommerce';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'store_hash', 'label' => 'Store hash', 'type' => 'text', 'required' => true, 'help' => 'The part after stores/ in the API path that BigCommerce shows.'],
            ['key' => 'token', 'label' => 'Access token', 'type' => 'password', 'required' => true, 'help' => 'Settings, Store-level API accounts. Choose Orders: modify.'],
        ];
    }

    private function call(string $op, string $method, string $path, array $o = []): ProviderResponse
    {
        return $this->http->call($op, $method, 'https://api.bigcommerce.com/stores/'.rawurlencode($this->credential('store_hash')).$path, $o + ['headers' => ['X-Auth-Token' => $this->credential('token')]]);
    }

    public function check(): Result
    {
        $r = $this->call('check', 'GET', '/v2/orders', ['query' => ['limit' => 1]]);

        return $r->ok() ? Result::ok(['external_account_id' => $this->credential('store_hash'), 'name' => $this->credential('store_hash')], $r->requestId) : $r->failure();
    }

    public function changedOrders(?string $cursor, ?string $since): Result
    {
        [$from, $page] = array_pad(explode('|', $cursor ?? ($since ?? now()->subDay()->toIso8601ZuluString()).'|1'), 2, '1');
        $r = $this->call('orders', 'GET', '/v2/orders', ['query' => ['min_date_modified' => $from, 'sort' => 'date_modified:asc', 'limit' => self::PAGE, 'page' => (int) $page]]);
        if (! $r->ok()) {
            return $r->failure();
        }
        // An empty list comes as "204 no content".
        $list = $r->json() ?? [];
        $orders = [];
        foreach ($list as $o) {
            if (! self::wanted($o)) {
                continue;
            }
            $full = $this->complete($o);
            if (! $full->isOk()) {
                return $full;
            }
            $orders[] = $full->data['order'];
        }
        $more = count($list) === self::PAGE;

        return Result::ok(['orders' => $orders, 'more' => $more, 'cursor' => $more ? $from.'|'.($page + 1) : ($list ? self::iso(end($list)['date_modified']) : $from).'|1'], $r->requestId);
    }

    /** 0 incomplete and 7 awaiting payment are not orders yet. */
    private static function wanted(array $o): bool
    {
        return ! in_array((int) $o['status_id'], [0, 7], true) && empty($o['order_is_digital']);
    }

    private static function iso(?string $t): ?string
    {
        return $t ? CarbonImmutable::parse($t)->utc()->toIso8601ZuluString() : null;
    }

    private function complete(array $o): Result
    {
        $a = $this->call('address', 'GET', "/v2/orders/{$o['id']}/shipping_addresses");
        if (! $a->ok()) {
            return $a->failure();
        }
        $p = $this->call('products', 'GET', "/v2/orders/{$o['id']}/products", ['query' => ['limit' => 250]]);
        if (! $p->ok()) {
            return $p->failure();
        }

        return Result::ok(['order' => self::normalise($o, $a->json() ?? [], $p->json() ?? [])], $p->requestId);
    }

    public function order(string $externalId): Result
    {
        $r = $this->call('order', 'GET', '/v2/orders/'.(int) $externalId);
        if (! $r->ok()) {
            return $r->status === 404 ? Result::refused('not_found', 'BigCommerce has no such order.', $r->requestId) : $r->failure();
        }

        return self::wanted($r->json()) ? $this->complete($r->json()) : Result::refused('not_found', 'This order is not ready to ship.', $r->requestId);
    }

    public static function normalise(array $o, array $addresses, array $products): array
    {
        $total = self::minor($o['total_inc_tax']);
        $cod = preg_match('/cash on delivery|\bcod\b/i', (string) $o['payment_method']) && ! in_array($o['payment_status'] ?? '', ['captured', 'paid'], true);
        $addr = fn (array $a) => ['name' => trim(($a['first_name'] ?? '').' '.($a['last_name'] ?? '')) ?: 'Customer', 'phone' => ($a['phone'] ?? '') ?: null, 'email' => ($a['email'] ?? '') ?: null, 'line1' => ($a['street_1'] ?? '') ?: '-', 'line2' => ($a['street_2'] ?? '') ?: null, 'city' => $a['city'] ?? null,
            'state' => $a['state'] ?? null, 'postal_code' => preg_replace('/\s+/', '', (string) ($a['zip'] ?? '')), 'country' => ($a['country_iso2'] ?? '') ?: 'IN'];
        $items = array_map(fn ($i) => ['external_item_id' => (string) $i['id'], 'external_product_id' => (string) $i['product_id'], 'external_variant_id' => empty($i['variant_id']) ? null : (string) $i['variant_id'], 'sku' => ($i['sku'] ?? '') ?: null, 'name' => $i['name'], 'quantity' => (int) $i['quantity'],
            'cancelled_quantity' => (int) ($i['quantity_refunded'] ?? 0), 'unit_price_minor' => self::minor($i['price_inc_tax']), 'tax_minor' => self::minor($i['total_tax'] ?? 0), 'total_minor' => self::minor($i['total_inc_tax'])],
            array_values(array_filter($products, fn ($i) => ($i['type'] ?? 'physical') === 'physical' && $i['quantity'] > 0 && empty($i['parent_order_product_id']))));

        return [
            'external_order_id' => (string) $o['id'], 'order_number' => '#'.$o['id'], 'placed_at' => self::iso($o['date_created']), 'source_updated_at' => self::iso($o['date_modified']), 'source_version' => self::iso($o['date_modified']),
            'cancelled_at' => in_array((int) $o['status_id'], [4, 5, 6], true) ? self::iso($o['date_modified']) : null, 'currency' => $o['currency_code'] ?? 'INR', 'payment_method' => $cod ? 'cod' : 'prepaid', 'cod_amount_minor' => $cod ? $total : 0,
            'payment_status' => $cod ? 'pending' : 'paid', 'subtotal_minor' => self::minor($o['subtotal_inc_tax'] ?? 0), 'discount_minor' => self::minor($o['discount_amount'] ?? 0) + self::minor($o['coupon_discount'] ?? 0), 'shipping_minor' => self::minor($o['shipping_cost_inc_tax'] ?? 0),
            'tax_minor' => self::minor($o['total_tax'] ?? 0), 'total_minor' => $total, 'tags' => [], 'notes' => ($o['customer_message'] ?? '') ?: null, 'shipping_address' => $addr($addresses[0] ?? $o['billing_address']), 'billing_address' => $addr($o['billing_address']), 'items' => $items,
            'hold_reason' => count($addresses) > 1 ? 'This order goes to several addresses. Split it by hand.' : ((int) $o['status_id'] === 12 ? 'BigCommerce asks for a manual check' : null),
        ];
    }

    public function fulfil(array $f): Result
    {
        $id = (int) $f['external_order_id'];
        $p = $this->call('products', 'GET', "/v2/orders/$id/products", ['query' => ['limit' => 250]]);
        if (! $p->ok()) {
            return $p->failure();
        }
        $address = collect($p->json())->pluck('order_address_id', 'id');
        $refs = [];
        foreach (collect($f['items'])->groupBy(fn ($i) => $address[(int) $i['external_item_id']] ?? 0) as $to => $items) {
            $r = $this->call('fulfil', 'POST', "/v2/orders/$id/shipments", ['json' => array_filter(['order_address_id' => (int) $to, 'tracking_number' => mb_substr(implode(', ', $f['awbs']), 0, 50), 'tracking_link' => $f['tracking_url'], 'shipping_method' => $f['courier'], 'comments' => $f['courier'],
                'items' => $items->map(fn ($i) => ['order_product_id' => (int) $i['external_item_id'], 'quantity' => $i['quantity']])->values()->all()])]);
            if (! $r->ok()) {
                return $r->failure((string) $r->json('0.message', ''));
            }
            $refs[] = $r->json('id');
        }

        return Result::ok(['external_ref' => implode(',', $refs)], $r->requestId);
    }

    public function registerWebhooks(string $url, string $secret): Result
    {
        $ids = [];
        foreach (['store/order/created', 'store/order/updated'] as $scope) {
            $r = $this->call('webhooks', 'POST', '/v3/hooks', ['json' => ['scope' => $scope, 'destination' => $url, 'is_active' => true, 'headers' => ['X-Webhook-Token' => $secret]]]);
            if (! $r->ok()) {
                return $r->failure();
            }
            $ids[] = $r->json('data.id');
        }

        return Result::ok(['ids' => $ids]);
    }

    public function verifyWebhook(array $headers, string $body, string $secret): bool
    {
        return hash_equals($secret, $headers['x-webhook-token'][0] ?? '');
    }

    public function parseWebhook(array $headers, array $body): array
    {
        return ['topic' => $body['scope'] ?? 'store/order/updated', 'event_id' => $body['hash'] ?? null, 'order' => null, 'order_id' => isset($body['data']['id']) ? (string) $body['data']['id'] : null];
    }
}
