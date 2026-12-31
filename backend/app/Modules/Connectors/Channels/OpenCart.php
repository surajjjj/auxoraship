<?php

namespace App\Modules\Connectors\Channels;

use App\Modules\Connectors\ChannelAdapter;
use App\Modules\Connectors\ProviderResponse;
use App\Modules\Connectors\Result;
use Carbon\CarbonImmutable;

/** OpenCart 4.1 and later. OpenCart has no API to read orders, so our own extension (stores/opencart) is installed in the store. */
final class OpenCart extends ChannelAdapter
{
    public static function code(): string
    {
        return 'opencart';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'url', 'label' => 'Store address', 'type' => 'text', 'required' => true, 'help' => 'For example https://your-store.com'],
            ['key' => 'key', 'label' => 'Key', 'type' => 'password', 'required' => true, 'help' => 'Install the Auxoraship extension in OpenCart first (Extensions, Installer, then Extensions, Modules). Its page shows this key.'],
        ];
    }

    private function call(string $op, string $method, string $action, array $o = []): ProviderResponse
    {
        $o['query'] = ['route' => 'extension/auxoraship/module/auxoraship.'.$action] + ($o['query'] ?? []);

        return $this->http->call($op, $method, rtrim($this->credential('url'), '/').'/index.php', $o + ['headers' => ['X-Auxoraship-Key' => $this->credential('key')]]);
    }

    private static function why(ProviderResponse $r): Result
    {
        return $r->ok() || $r->status === 404 && ! $r->json('error') ? Result::refused('no_extension', 'This store did not answer. Install the Auxoraship extension in OpenCart and switch it on.', $r->requestId) : $r->failure((string) $r->json('error', ''));
    }

    public function check(): Result
    {
        $r = $this->call('check', 'GET', 'check');
        $host = parse_url($this->credential('url'), PHP_URL_HOST);

        return $r->ok() && $r->json('ok') ? Result::ok(['external_account_id' => $host, 'name' => $r->json('store') ?: $host], $r->requestId) : self::why($r);
    }

    public function changedOrders(?string $cursor, ?string $since): Result
    {
        [$from, $after] = array_pad(explode('|', $cursor ?? CarbonImmutable::parse($since ?? '-1 day')->timestamp.'|0'), 2, '0');
        $r = $this->call('orders', 'GET', 'orders', ['query' => ['since' => (int) $from, 'after' => (int) $after, 'limit' => 50]]);
        if (! $r->ok() || ! is_array($r->json('orders'))) {
            return self::why($r);
        }
        $list = array_values(array_filter($r->json('orders')));
        $last = $list ? end($list) : null;

        return Result::ok(['orders' => array_map(self::normalise(...), array_values(array_filter($list, self::wanted(...)))), 'more' => (bool) $r->json('more'), 'cursor' => $last ? $last['modified'].'|'.$last['order_id'] : "$from|$after"], $r->requestId);
    }

    /** An order without a delivery method has only downloads. */
    private static function wanted(array $o): bool
    {
        return ! empty($o['shipping_method']['code'] ?? $o['shipping_method']);
    }

    public function order(string $externalId): Result
    {
        $r = $this->call('order', 'GET', 'order', ['query' => ['order_id' => (int) $externalId]]);
        if ($r->status === 404 && $r->json('error')) {
            return Result::refused('not_found', 'OpenCart has no such order.', $r->requestId);
        }
        if (! $r->ok() || ! $r->json('order')) {
            return self::why($r);
        }

        return self::wanted($r->json('order')) ? Result::ok(['order' => self::normalise($r->json('order'))], $r->requestId) : Result::refused('not_found', 'This order has nothing to ship.', $r->requestId);
    }

    public static function normalise(array $o): array
    {
        // OpenCart keeps amounts in the store currency, with the rate that the buyer got.
        $rate = (float) ($o['currency_value'] ?: 1);
        $m = fn ($v) => self::minor((float) $v * $rate);
        $text = fn ($v) => html_entity_decode(trim((string) $v), ENT_QUOTES, 'UTF-8');
        $pay = is_array($o['payment_method']) ? ($o['payment_method']['code'] ?? '') : (string) $o['payment_method'];
        $cod = str_starts_with($pay, 'cod');
        $total = $m($o['total']);
        $sum = fn (string $code) => $m(collect($o['totals'])->where('code', $code)->sum(fn ($t) => (float) $t['value']));
        $time = fn (int $t) => CarbonImmutable::createFromTimestampUTC($t)->toIso8601ZuluString();
        $addr = fn (string $t) => $text($o[$t.'_address_1']) === '' ? null : ['name' => $text($o[$t.'_firstname'].' '.$o[$t.'_lastname']) ?: 'Customer', 'phone' => ($o['telephone'] ?? '') ?: null, 'email' => $o['email'] ?: null,
            'line1' => implode(', ', array_filter([$text($o[$t.'_company']), $text($o[$t.'_address_1'])])), 'line2' => $text($o[$t.'_address_2']) ?: null, 'city' => $text($o[$t.'_city']), 'state' => $text($o[$t.'_zone']) ?: null, 'postal_code' => preg_replace('/\s+/', '', (string) $o[$t.'_postcode']), 'country' => $o[$t.'_iso_code_2'] ?: 'IN'];
        $slow = preg_match('/^(bank_transfer|cheque)/', $pay) && $o['pending'];

        return [
            'external_order_id' => (string) $o['order_id'], 'order_number' => '#'.$o['order_id'], 'placed_at' => $time($o['added']), 'source_updated_at' => $time($o['modified']), 'source_version' => $o['modified'].'/'.$o['order_status_id'], 'cancelled_at' => $o['cancelled'] ? $time($o['modified']) : null,
            'currency' => $o['currency_code'], 'payment_method' => $cod ? 'cod' : 'prepaid', 'cod_amount_minor' => $cod ? $total : 0, 'payment_status' => $cod || $slow ? 'pending' : 'paid', 'subtotal_minor' => $sum('sub_total'), 'discount_minor' => abs($sum('coupon')), 'shipping_minor' => $sum('shipping'), 'tax_minor' => $sum('tax'), 'total_minor' => $total,
            'tags' => [], 'notes' => $text($o['comment']) ?: null, 'shipping_address' => $addr('shipping'), 'billing_address' => $addr('payment'),
            'items' => array_map(fn ($i) => ['external_item_id' => (string) $i['order_product_id'], 'external_product_id' => (string) $i['product_id'], 'external_variant_id' => $i['options'] ? mb_substr(implode(', ', $i['options']), 0, 190) : null, 'sku' => $text($i['model']) ?: null, 'name' => $text($i['name']).($i['options'] ? ' ('.$text(implode(', ', $i['options'])).')' : ''),
                'quantity' => $i['quantity'], 'unit_price_minor' => $m($i['price'] + $i['tax']), 'tax_minor' => $m($i['tax'] * $i['quantity']), 'total_minor' => $m(($i['price'] + $i['tax']) * $i['quantity'])], array_values(array_filter($o['products'], fn ($i) => $i['quantity'] > 0))),
            'hold_reason' => $slow ? 'Bank transfer or cheque. Check that the money has come.' : null,
        ];
    }

    public function fulfil(array $f): Result
    {
        $r = $this->call('fulfil', 'POST', 'ship', ['json' => ['order_id' => (int) $f['external_order_id'], 'tracking_number' => implode(', ', $f['awbs']), 'courier' => $f['courier'], 'tracking_url' => $f['tracking_url'], 'complete' => $f['complete']]]);

        return $r->ok() && $r->json('ok') ? Result::ok(['external_ref' => implode(', ', $f['awbs'])], $r->requestId) : self::why($r);
    }

    public function registerWebhooks(string $url, string $secret): Result
    {
        $r = $this->call('webhooks', 'POST', 'connect', ['json' => ['url' => $url, 'secret' => $secret]]);

        return $r->ok() && $r->json('ok') ? Result::ok(['ids' => ['extension']], $r->requestId) : self::why($r);
    }

    public function verifyWebhook(array $headers, string $body, string $secret): bool
    {
        return hash_equals(hash_hmac('sha256', $body, $secret), $headers['x-auxoraship-signature'][0] ?? '');
    }

    public function parseWebhook(array $headers, array $body): array
    {
        return ['topic' => 'order.changed', 'event_id' => $body['id'] ?? null, 'order' => null, 'order_id' => isset($body['order_id']) ? (string) $body['order_id'] : null];
    }

    public static function webhookHelp(): string
    {
        return 'The Auxoraship extension in your store reports changes by itself. There is nothing to add by hand.';
    }
}
