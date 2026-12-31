<?php

namespace App\Modules\Connectors\Channels;

use App\Modules\Connectors\ChannelAdapter;
use App\Modules\Connectors\ProviderResponse;
use App\Modules\Connectors\Result;

final class WooCommerce extends ChannelAdapter
{
    public static function code(): string
    {
        return 'woocommerce';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'url', 'label' => 'Store address', 'type' => 'text', 'required' => true, 'help' => 'For example https://your-store.com'],
            ['key' => 'consumer_key', 'label' => 'Consumer key', 'type' => 'text', 'required' => true, 'help' => 'WooCommerce, Settings, Advanced, REST API. Choose Read/Write.'],
            ['key' => 'consumer_secret', 'label' => 'Consumer secret', 'type' => 'password', 'required' => true],
        ];
    }

    private function call(string $op, string $method, string $path, array $o = []): ProviderResponse
    {
        return $this->http->call($op, $method, rtrim($this->credential('url'), '/').'/wp-json/wc/v3'.$path, $o + ['basic' => [$this->credential('consumer_key'), $this->credential('consumer_secret')]]);
    }

    public function check(): Result
    {
        $r = $this->call('check', 'GET', '/orders', ['query' => ['per_page' => 1]]);
        if (! $r->ok()) {
            return $r->failure();
        }
        if (! is_array($r->json())) {
            return Result::refused('not_woocommerce', 'This address did not answer like a WooCommerce store. Turn on pretty permalinks in WordPress.', $r->requestId);
        }
        $host = parse_url($this->credential('url'), PHP_URL_HOST);

        return Result::ok(['external_account_id' => $host, 'name' => $host], $r->requestId);
    }

    public function changedOrders(?string $cursor, ?string $since): Result
    {
        [$from, $page] = array_pad(explode('|', $cursor ?? (($since ?? now()->subDay()->toIso8601ZuluString()).'|1')), 2, '1');
        $r = $this->call('orders', 'GET', '/orders', ['query' => ['modified_after' => rtrim($from, 'Z'), 'dates_are_gmt' => 'true', 'orderby' => 'modified', 'order' => 'asc', 'per_page' => 50, 'page' => (int) $page]]);
        if (! $r->ok()) {
            return $r->failure();
        }
        $list = $r->json() ?? [];
        $more = (int) ($r->header('X-WP-TotalPages') ?? 1) > (int) $page;
        $last = $list ? end($list)['date_modified_gmt'].'Z' : $from;

        return Result::ok(['orders' => array_map(self::normalise(...), array_values(array_filter($list, self::wanted(...)))), 'more' => $more, 'cursor' => $more ? $from.'|'.($page + 1) : "$last|1"], $r->requestId);
    }

    private static function wanted(array $o): bool
    {
        return ! in_array($o['status'], ['checkout-draft', 'auto-draft', 'trash'], true) && ! ($o['status'] === 'pending' && $o['payment_method'] !== 'cod');
    }

    public function order(string $externalId): Result
    {
        $r = $this->call('order', 'GET', '/orders/'.(int) $externalId);

        return $r->ok() ? Result::ok(['order' => self::normalise($r->json())], $r->requestId) : $r->failure();
    }

    public static function normalise(array $o): array
    {
        $cod = $o['payment_method'] === 'cod' && empty($o['date_paid_gmt']);
        $total = self::minor($o['total']);
        $addr = fn (array $a, array $b) => trim(($a['address_1'] ?? '').($a['city'] ?? '')) === '' ? null : [
            'name' => trim(($a['first_name'] ?? '').' '.($a['last_name'] ?? '')) ?: 'Customer', 'phone' => ($a['phone'] ?? '') ?: ($b['phone'] ?? null), 'email' => $b['email'] ?? null, 'line1' => $a['address_1'] ?: '-', 'line2' => $a['address_2'] ?? null,
            'city' => $a['city'], 'state' => IndianStates::name($a['state'] ?? '', $a['country'] ?? 'IN'), 'postal_code' => preg_replace('/\s+/', '', (string) $a['postcode']), 'country' => $a['country'] ?: 'IN'];
        $billing = $addr($o['billing'], $o['billing']);
        $items = array_map(fn ($i) => [
            'external_item_id' => (string) $i['id'], 'external_product_id' => (string) $i['product_id'], 'external_variant_id' => $i['variation_id'] ? (string) $i['variation_id'] : null, 'sku' => $i['sku'] ?: null, 'name' => $i['name'], 'quantity' => (int) $i['quantity'],
            'unit_price_minor' => (int) round((self::minor($i['subtotal']) + self::minor($i['subtotal_tax'])) / max(1, $i['quantity'])), 'discount_minor' => max(0, self::minor($i['subtotal']) - self::minor($i['total'])),
            'tax_minor' => self::minor($i['total_tax']), 'total_minor' => self::minor($i['total']) + self::minor($i['total_tax']),
        ], array_values(array_filter($o['line_items'], fn ($i) => $i['quantity'] > 0)));

        return [
            'external_order_id' => (string) $o['id'], 'order_number' => '#'.$o['number'], 'placed_at' => $o['date_created_gmt'].'Z', 'source_updated_at' => $o['date_modified_gmt'].'Z', 'source_version' => $o['date_modified_gmt'],
            'cancelled_at' => in_array($o['status'], ['cancelled', 'failed', 'refunded'], true) ? $o['date_modified_gmt'].'Z' : null, 'currency' => $o['currency'],
            'payment_method' => $cod ? 'cod' : 'prepaid', 'cod_amount_minor' => $cod ? $total : 0, 'payment_status' => $o['status'] === 'refunded' ? 'refunded' : ($cod ? 'pending' : 'paid'),
            'subtotal_minor' => array_sum(array_column($items, 'total_minor')), 'discount_minor' => self::minor($o['discount_total']), 'shipping_minor' => self::minor($o['shipping_total']) + self::minor($o['shipping_tax']), 'tax_minor' => self::minor($o['total_tax']), 'total_minor' => $total,
            'tags' => [], 'notes' => $o['customer_note'] ?: null, 'shipping_address' => $addr($o['shipping'], $o['billing']) ?? $billing, 'billing_address' => $billing, 'items' => $items,
        ];
    }

    public function fulfil(array $f): Result
    {
        $id = (int) $f['external_order_id'];
        $text = $f['courier'].' tracking number: '.implode(', ', $f['awbs']).($f['tracking_url'] ? "\n".$f['tracking_url'] : '');
        // WooCommerce itself has no tracking field, so the numbers go into the order data and a note to the buyer.
        $r = $this->call('fulfil', 'PUT', "/orders/$id", ['json' => array_filter(['status' => $f['complete'] ? 'completed' : null, 'meta_data' => [
            ['key' => '_auxoraship_awb', 'value' => implode(',', $f['awbs'])], ['key' => '_auxoraship_courier', 'value' => $f['courier']], ['key' => '_auxoraship_tracking_url', 'value' => (string) $f['tracking_url']]]])]);
        if (! $r->ok()) {
            return $r->failure();
        }
        $n = $this->call('note', 'POST', "/orders/$id/notes", ['json' => ['note' => $text, 'customer_note' => true]]);

        return Result::ok(['external_ref' => (string) $n->json('id', '')], $r->requestId);
    }

    public function registerWebhooks(string $url, string $secret): Result
    {
        $ids = [];
        foreach (['order.created', 'order.updated', 'order.deleted'] as $topic) {
            $r = $this->call('webhooks', 'POST', '/webhooks', ['json' => ['name' => "Auxoraship $topic", 'topic' => $topic, 'delivery_url' => $url, 'secret' => $secret, 'status' => 'active']]);
            if (! $r->ok()) {
                return $r->failure();
            }
            $ids[] = $r->json('id');
        }

        return Result::ok(['ids' => $ids]);
    }

    public function verifyWebhook(array $headers, string $body, string $secret): bool
    {
        // WooCommerce sends an unsigned "webhook_id=…" ping when a webhook is saved.
        return hash_equals(base64_encode(hash_hmac('sha256', $body, $secret, true)), $headers['x-wc-webhook-signature'][0] ?? '');
    }

    public function parseWebhook(array $headers, array $body): array
    {
        $topic = $headers['x-wc-webhook-topic'][0] ?? '';
        $full = isset($body['line_items'], $body['date_modified_gmt']) && self::wanted($body);

        return ['topic' => $topic, 'event_id' => $headers['x-wc-webhook-delivery-id'][0] ?? null, 'order' => $full ? self::normalise($body) : null, 'order_id' => null];
    }
}
