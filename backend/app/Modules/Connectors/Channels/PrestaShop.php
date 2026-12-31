<?php

namespace App\Modules\Connectors\Channels;

use App\Modules\Connectors\ChannelAdapter;
use App\Modules\Connectors\ProviderResponse;
use App\Modules\Connectors\Result;
use Carbon\CarbonImmutable;

/** PrestaShop webservice (version 8 and 9). It writes only XML and has no webhooks. */
final class PrestaShop extends ChannelAdapter
{
    protected const PER_MINUTE = 300;

    private const PAGE = 25;

    /** @var array<string, array> Countries, states and so on that were read already in this run. */
    private array $known = [];

    public static function code(): string
    {
        return 'prestashop';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'url', 'label' => 'Store address', 'type' => 'text', 'required' => true, 'help' => 'For example https://your-store.com'],
            ['key' => 'key', 'label' => 'Webservice key', 'type' => 'password', 'required' => true, 'help' => 'Advanced parameters, Webservice. View: orders, order_states, order_carriers, addresses, customers, countries, states, currencies. Also PATCH for order_carriers and POST for order_histories.'],
            ['key' => 'timezone', 'label' => 'Time zone of the store', 'type' => 'text', 'required' => false, 'help' => 'PrestaShop sends times without a zone. Empty means Asia/Kolkata.'],
            ['key' => 'shipped_state', 'label' => 'ID of the status "Shipped"', 'type' => 'text', 'required' => false, 'help' => 'Shop parameters, Order settings, Statuses. Usually 4. Leave empty to send only the tracking number.'],
        ];
    }

    private function call(string $op, string $method, string $path, array $o = []): ProviderResponse
    {
        $o['query'] = ($o['query'] ?? []) + ($method === 'GET' ? ['output_format' => 'JSON'] : []);

        return $this->http->call($op, $method, rtrim($this->credential('url'), '/').'/api'.$path, $o + ['basic' => [$this->credential('key'), '']]);
    }

    private function zone(): string
    {
        $z = $this->credential('timezone');

        return in_array($z, timezone_identifiers_list(), true) ? $z : 'Asia/Kolkata';
    }

    public function check(): Result
    {
        $r = $this->call('check', 'GET', '/orders', ['query' => ['limit' => '1', 'display' => '[id]']]);
        if (! $r->ok()) {
            return $r->failure();
        }
        if (! is_array($r->json())) {
            return Result::refused('not_prestashop', 'This address did not answer like a PrestaShop webservice. Turn the webservice on.', $r->requestId);
        }
        $host = parse_url($this->credential('url'), PHP_URL_HOST);

        return Result::ok(['external_account_id' => $host, 'name' => $host], $r->requestId);
    }

    public function changedOrders(?string $cursor, ?string $since): Result
    {
        [$from, $offset] = array_pad(explode('|', $cursor ?? CarbonImmutable::parse($since ?? '-1 day')->setTimezone($this->zone())->format('Y-m-d H:i:s').'|0'), 2, '0');
        $r = $this->call('orders', 'GET', '/orders', ['query' => ['display' => 'full', 'date' => '1', 'filter[date_upd]' => "[$from,2099-01-01 00:00:00]", 'sort' => '[date_upd_ASC,id_ASC]', 'limit' => ((int) $offset).','.self::PAGE]]);
        if (! $r->ok()) {
            return $r->failure();
        }
        $list = $r->json('orders') ?? [];
        $orders = [];
        foreach ($list as $o) {
            $full = $this->complete($o);
            if (! $full->isOk()) {
                return $full;
            }
            if ($full->data['order']) {
                $orders[] = $full->data['order'];
            }
        }
        $more = count($list) === self::PAGE;

        return Result::ok(['orders' => $orders, 'more' => $more, 'cursor' => $more ? $from.'|'.($offset + self::PAGE) : ($list ? end($list)['date_upd'] : $from).'|0'], $r->requestId);
    }

    public function order(string $externalId): Result
    {
        $r = $this->call('order', 'GET', '/orders/'.(int) $externalId);
        if (! $r->ok()) {
            return $r->status === 404 ? Result::refused('not_found', 'PrestaShop has no such order.', $r->requestId) : $r->failure();
        }
        $full = $this->complete($r->json('order'));

        return $full->isOk() && ! $full->data['order'] ? Result::refused('not_found', 'This order is not paid yet.', $r->requestId) : $full;
    }

    /** Reads one linked record. @throws \RuntimeException when the store does not answer, so an order is never saved with half its data. */
    private function linked(string $list, string $one, mixed $id): array
    {
        if (! (int) $id) {
            return [];
        }

        return $this->known["$list:$id"] ??= (function () use ($list, $one, $id) {
            $r = $this->call($list, 'GET', "/$list/".(int) $id);
            if ($r->status === 404) {
                return [];
            }
            if (! $r->ok()) {
                throw new \RuntimeException($r->failure()->message." ($list)");
            }

            return (array) $r->json($one, []);
        })();
    }

    private function complete(array $o): Result
    {
        try {
            $state = $this->linked('order_states', 'order_state', $o['current_state']);
            $cod = str_contains((string) $o['module'], 'cashondelivery') || $o['module'] === 'cod';
            // Text fields come as one text, or as a list with one entry for each language.
            $template = json_encode($state['template'] ?? '');
            $dead = preg_match('/order_canceled|"refund|payment_error/', $template) === 1;
            if (! $dead && ! $cod && ! (int) $o['valid']) {
                return Result::ok(['order' => null]);
            }
            $email = $this->linked('customers', 'customer', $o['id_customer'])['email'] ?? null;
            $ship = $this->address($o['id_address_delivery'], $email);
            $bill = $this->address($o['id_address_invoice'], $email);
            $currency = $this->linked('currencies', 'currency', $o['id_currency'])['iso_code'] ?? 'INR';
        } catch (\RuntimeException $e) {
            return Result::unknown($e->getMessage());
        }
        $time = fn (string $t) => CarbonImmutable::parse($t, $this->zone())->utc()->toIso8601ZuluString();
        $total = self::minor($o['total_paid_tax_incl']);
        $items = array_map(fn ($i) => ['external_item_id' => (string) $i['id'], 'external_product_id' => (string) $i['product_id'], 'external_variant_id' => (int) $i['product_attribute_id'] ? (string) $i['product_attribute_id'] : null, 'sku' => ($i['product_reference'] ?? '') ?: null, 'name' => $i['product_name'],
            'quantity' => (int) $i['product_quantity'], 'unit_price_minor' => self::minor($i['unit_price_tax_incl']), 'tax_minor' => (self::minor($i['unit_price_tax_incl']) - self::minor($i['unit_price_tax_excl'])) * (int) $i['product_quantity'],
            'total_minor' => self::minor($i['unit_price_tax_incl']) * (int) $i['product_quantity']], array_values(array_filter($o['associations']['order_rows'] ?? [], fn ($i) => $i['product_quantity'] > 0)));

        return Result::ok(['order' => [
            'external_order_id' => (string) $o['id'], 'order_number' => $o['reference'], 'placed_at' => $time($o['date_add']), 'source_updated_at' => $time($o['date_upd']), 'source_version' => $o['date_upd'].'/'.$o['current_state'], 'cancelled_at' => $dead ? $time($o['date_upd']) : null,
            'currency' => $currency, 'payment_method' => $cod ? 'cod' : 'prepaid', 'cod_amount_minor' => $cod ? $total : 0, 'payment_status' => $cod ? 'pending' : 'paid', 'subtotal_minor' => self::minor($o['total_products_wt']), 'discount_minor' => self::minor($o['total_discounts_tax_incl']),
            'shipping_minor' => self::minor($o['total_shipping_tax_incl']), 'tax_minor' => max(0, $total - self::minor($o['total_paid_tax_excl'])), 'total_minor' => $total, 'tags' => [], 'notes' => ($o['note'] ?? '') ?: null, 'shipping_address' => $ship, 'billing_address' => $bill, 'items' => $items,
        ]]);
    }

    private function address(mixed $id, ?string $email): ?array
    {
        $a = $this->linked('addresses', 'address', $id);
        if (! $a) {
            return null;
        }
        $country = $this->linked('countries', 'country', $a['id_country'])['iso_code'] ?? 'IN';

        return ['name' => trim($a['firstname'].' '.$a['lastname']) ?: 'Customer', 'phone' => ($a['phone_mobile'] ?? '') ?: (($a['phone'] ?? '') ?: null), 'email' => $email, 'line1' => $a['address1'] ?: '-', 'line2' => ($a['address2'] ?? '') ?: null, 'city' => $a['city'],
            'state' => $this->linked('states', 'state', $a['id_state'] ?? 0)['name'] ?? null, 'postal_code' => preg_replace('/\s+/', '', (string) $a['postcode']), 'country' => $country];
    }

    private static function xml(string $name, array $fields): string
    {
        $x = '';
        foreach ($fields as $k => $v) {
            $x .= "<$k>".htmlspecialchars((string) $v, ENT_XML1)."</$k>";
        }

        return '<?xml version="1.0" encoding="UTF-8"?><prestashop xmlns:xlink="http://www.w3.org/1999/xlink"><'.$name.'>'.$x.'</'.$name.'></prestashop>';
    }

    public function fulfil(array $f): Result
    {
        $id = (int) $f['external_order_id'];
        $c = $this->call('order_carriers', 'GET', '/order_carriers', ['query' => ['filter[id_order]' => "[$id]", 'display' => '[id]']]);
        if (! $c->ok()) {
            return $c->failure();
        }
        $row = $c->json('order_carriers.0.id');
        if (! $row) {
            return Result::refused('no_carrier_row', 'PrestaShop has no delivery line for this order, so the tracking number was not saved.', $c->requestId);
        }
        $r = $this->call('fulfil', 'PATCH', "/order_carriers/$row", ['body' => self::xml('order_carrier', ['id' => $row, 'tracking_number' => mb_substr(implode(', ', $f['awbs']), 0, 64)]), 'type' => 'application/xml']);
        if (! $r->ok()) {
            return $r->failure();
        }
        if ($f['complete'] && ($state = (int) $this->credential('shipped_state'))) {
            $h = $this->call('status', 'POST', '/order_histories', ['body' => self::xml('order_history', ['id_order' => $id, 'id_order_state' => $state]), 'type' => 'application/xml']);
            if (! $h->ok()) {
                return $h->failure('The tracking number was saved, but PrestaShop did not change the order status.');
            }
        }

        return Result::ok(['external_ref' => (string) $row], $r->requestId);
    }

    public function registerWebhooks(string $url, string $secret): Result
    {
        return Result::unavailable('PrestaShop has no webhooks.');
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
        return 'PrestaShop has no webhooks. Auxoraship checks for changed orders every 5 minutes.';
    }
}
