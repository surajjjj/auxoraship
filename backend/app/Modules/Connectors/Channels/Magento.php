<?php

namespace App\Modules\Connectors\Channels;

use App\Modules\Connectors\ChannelAdapter;
use App\Modules\Connectors\ProviderResponse;
use App\Modules\Connectors\Result;
use Carbon\CarbonImmutable;

/** Magento 2 and Adobe Commerce REST API. It has no webhooks of its own, so orders are asked for every few minutes. */
final class Magento extends ChannelAdapter
{
    private const PAGE = 50;

    public static function code(): string
    {
        return 'magento';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'url', 'label' => 'Store address', 'type' => 'text', 'required' => true, 'help' => 'For example https://your-store.com'],
            ['key' => 'token', 'label' => 'Integration access token', 'type' => 'password', 'required' => true, 'help' => 'System, Extensions, Integrations. Allow Sales. Also allow access tokens as standalone bearer tokens under Stores, Configuration, Services, OAuth.'],
            ['key' => 'store_code', 'label' => 'Store code', 'type' => 'text', 'required' => false, 'help' => 'Leave empty for all stores.'],
        ];
    }

    private function call(string $op, string $method, string $path, array $o = []): ProviderResponse
    {
        $code = $this->credential('store_code');

        return $this->http->call($op, $method, rtrim($this->credential('url'), '/').'/rest/'.($code === '' ? '' : rawurlencode($code).'/').'V1'.$path, $o + ['headers' => ['Authorization' => 'Bearer '.$this->credential('token')]]);
    }

    private static function search(array $filters, int $size, int $page = 1): array
    {
        $q = ['pageSize' => $size, 'currentPage' => $page, 'sortOrders' => [['field' => 'updated_at', 'direction' => 'ASC'], ['field' => 'entity_id', 'direction' => 'ASC']], 'filter_groups' => []];
        foreach ($filters as [$field, $value, $type]) {
            $q['filter_groups'][] = ['filters' => [['field' => $field, 'value' => $value, 'condition_type' => $type]]];
        }

        return ['query' => ['searchCriteria' => $q]];
    }

    public function check(): Result
    {
        $r = $this->call('check', 'GET', '/orders', self::search([], 1));
        if (! $r->ok()) {
            return $r->failure((string) $r->json('message', ''));
        }
        if (! array_key_exists('total_count', (array) $r->json())) {
            return Result::refused('not_magento', 'This address did not answer like a Magento store.', $r->requestId);
        }
        $host = parse_url($this->credential('url'), PHP_URL_HOST);

        return Result::ok(['external_account_id' => $host.($this->credential('store_code') ? '/'.$this->credential('store_code') : ''), 'name' => $host], $r->requestId);
    }

    public function changedOrders(?string $cursor, ?string $since): Result
    {
        [$from, $page] = array_pad(explode('|', $cursor ?? CarbonImmutable::parse($since ?? '-1 day')->utc()->format('Y-m-d H:i:s').'|1'), 2, '1');
        $r = $this->call('orders', 'GET', '/orders', self::search([['updated_at', $from, 'gteq']], self::PAGE, (int) $page));
        if (! $r->ok()) {
            return $r->failure((string) $r->json('message', ''));
        }
        $list = $r->json('items') ?? [];
        $more = (int) $r->json('total_count', 0) > self::PAGE * (int) $page;

        return Result::ok(['orders' => array_map(self::normalise(...), array_values(array_filter($list, self::wanted(...)))), 'more' => $more, 'cursor' => $more ? $from.'|'.($page + 1) : ($list ? end($list)['updated_at'] : $from).'|1'], $r->requestId);
    }

    private static function wanted(array $o): bool
    {
        return ! in_array($o['state'] ?? '', ['pending_payment', 'payment_review'], true);
    }

    public function order(string $externalId): Result
    {
        $r = $this->call('order', 'GET', '/orders/'.(int) $externalId);

        return $r->ok() ? Result::ok(['order' => self::normalise($r->json())], $r->requestId) : ($r->status === 404 ? Result::refused('not_found', 'Magento has no such order.', $r->requestId) : $r->failure((string) $r->json('message', '')));
    }

    public static function normalise(array $o): array
    {
        $total = self::minor($o['grand_total'] ?? 0);
        $due = self::minor($o['total_due'] ?? $o['grand_total'] ?? 0);
        $cod = data_get($o, 'payment.method') === 'cashondelivery' && $due > 0;
        $addr = fn (?array $a) => $a ? ['name' => trim(($a['firstname'] ?? '').' '.($a['lastname'] ?? '')) ?: 'Customer', 'phone' => $a['telephone'] ?? null, 'email' => $a['email'] ?? $o['customer_email'] ?? null, 'line1' => $a['street'][0] ?? '-',
            'line2' => implode(', ', array_filter(array_slice($a['street'] ?? [], 1))) ?: null, 'city' => $a['city'] ?? null, 'state' => ($a['region'] ?? null) ?: IndianStates::name($a['region_code'] ?? null, $a['country_id'] ?? 'IN'),
            'postal_code' => preg_replace('/\s+/', '', (string) ($a['postcode'] ?? '')), 'country' => $a['country_id'] ?? 'IN'] : null;
        $utc = fn (?string $t) => $t ? str_replace(' ', 'T', $t).'Z' : null;
        // A configurable product comes as two lines: the one that was bought, and its variant as a child. Only the first is shipped.
        $items = array_map(fn ($i) => ['external_item_id' => (string) $i['item_id'], 'external_product_id' => (string) ($i['product_id'] ?? ''), 'sku' => $i['sku'] ?? null, 'name' => $i['name'] ?? $i['sku'], 'quantity' => (int) $i['qty_ordered'],
            'cancelled_quantity' => (int) (($i['qty_canceled'] ?? 0) + ($i['qty_refunded'] ?? 0)), 'unit_price_minor' => self::minor($i['price_incl_tax'] ?? $i['price'] ?? 0), 'discount_minor' => self::minor($i['discount_amount'] ?? 0), 'tax_minor' => self::minor($i['tax_amount'] ?? 0),
            'total_minor' => max(0, self::minor($i['row_total_incl_tax'] ?? $i['row_total'] ?? 0) - self::minor($i['discount_amount'] ?? 0))],
            array_values(array_filter($o['items'] ?? [], fn ($i) => empty($i['parent_item_id']) && ! in_array($i['product_type'] ?? '', ['virtual', 'downloadable'], true) && $i['qty_ordered'] >= 1)));
        $ship = data_get($o, 'extension_attributes.shipping_assignments.0.shipping.address') ?? $o['billing_address'] ?? null;

        return [
            'external_order_id' => (string) $o['entity_id'], 'order_number' => '#'.$o['increment_id'], 'placed_at' => $utc($o['created_at']), 'source_updated_at' => $utc($o['updated_at']), 'source_version' => $o['updated_at'],
            'cancelled_at' => in_array($o['state'] ?? '', ['canceled', 'closed'], true) ? $utc($o['updated_at']) : null, 'currency' => $o['order_currency_code'] ?? 'INR', 'payment_method' => $cod ? ($due < $total ? 'partial_cod' : 'cod') : 'prepaid', 'cod_amount_minor' => $cod ? min($due, $total) : 0,
            'payment_status' => $cod ? 'pending' : ($due > 0 ? 'pending' : 'paid'), 'subtotal_minor' => self::minor($o['subtotal_incl_tax'] ?? $o['subtotal'] ?? 0), 'discount_minor' => abs(self::minor($o['discount_amount'] ?? 0)),
            'shipping_minor' => self::minor($o['shipping_incl_tax'] ?? $o['shipping_amount'] ?? 0), 'tax_minor' => self::minor($o['tax_amount'] ?? 0), 'total_minor' => $total, 'tags' => [], 'notes' => $o['customer_note'] ?? null,
            'shipping_address' => $addr($ship), 'billing_address' => $addr($o['billing_address'] ?? null), 'items' => $items,
            'hold_reason' => ($o['state'] ?? '') === 'holded' ? 'On hold in Magento' : null,
        ];
    }

    public function fulfil(array $f): Result
    {
        $r = $this->call('fulfil', 'POST', '/order/'.(int) $f['external_order_id'].'/ship', ['json' => ['items' => array_map(fn ($i) => ['order_item_id' => (int) $i['external_item_id'], 'qty' => $i['quantity']], $f['items']), 'notify' => true,
            'tracks' => array_map(fn ($a) => ['track_number' => $a, 'title' => $f['courier'], 'carrier_code' => 'custom'], $f['awbs'])]]);

        return $r->ok() ? Result::ok(['external_ref' => (string) $r->json()], $r->requestId) : $r->failure((string) $r->json('message', ''));
    }

    public function registerWebhooks(string $url, string $secret): Result
    {
        return Result::unavailable('Magento has no webhooks of its own.');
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
        return 'Magento has no webhooks of its own. Auxoraship checks for changed orders every 5 minutes.';
    }
}
