<?php

namespace App\Modules\Connectors\Channels;

use App\Modules\Connectors\ChannelAdapter;
use App\Modules\Connectors\LoginFailed;
use App\Modules\Connectors\ProviderResponse;
use App\Modules\Connectors\Result;
use App\Modules\Connectors\Vault;

/** Wix eCommerce Orders API with an API key, or with the Auxoraship app. Webhooks need a published Wix app, so orders are asked for every few minutes. */
final class Wix extends ChannelAdapter
{
    public static function code(): string
    {
        return 'wix';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'api_key', 'label' => 'API key', 'type' => 'password', 'required' => true, 'help' => 'Wix account settings, API Keys Manager. Allow: Manage Orders.'],
            ['key' => 'site_id', 'label' => 'Site ID', 'type' => 'text', 'required' => true, 'help' => 'The long ID after /dashboard/ in the address of your Wix dashboard.'],
        ];
    }

    private function token(): string
    {
        $t = Vault::get($this->account, 'oauth_access');
        if (is_string($t)) {
            return $t;
        }
        $r = $this->http->call('login', 'POST', 'https://www.wixapis.com/oauth2/token', ['secret' => true, 'json' => ['grant_type' => 'client_credentials', 'client_id' => $this->credential('app_id'), 'client_secret' => $this->credential('app_secret'), 'instance_id' => $this->credential('instance_id')]]);
        if (! $r->ok() || ! $r->json('access_token')) {
            throw new LoginFailed('Wix did not accept the login. Check that the app is still installed on this site.', in_array($r->status, [400, 401, 403, 404], true));
        }
        Vault::put($this->account, 'oauth_access', $r->json('access_token'), now()->addSeconds(max(60, (int) $r->json('expires_in', 14400) - 300)));

        return $r->json('access_token');
    }

    private function call(string $op, string $method, string $path, array $json = []): ProviderResponse
    {
        // An app gets a token for one site. An API key names the site in a header.
        $login = $this->viaApp() ? ['Authorization' => $this->token()] : ['Authorization' => $this->credential('api_key'), 'wix-site-id' => $this->credential('site_id')];

        return $this->http->call($op, $method, 'https://www.wixapis.com/ecom/v1'.$path, ['headers' => $login] + ($method === 'GET' ? [] : ['json' => $json]));
    }

    public function check(): Result
    {
        $r = $this->call('check', 'POST', '/orders/search', ['search' => ['cursorPaging' => ['limit' => 1]]]);

        return $r->ok() ? Result::ok(['external_account_id' => $this->viaApp() ? $this->credential('instance_id') : $this->credential('site_id'), 'name' => 'Wix'], $r->requestId) : $r->failure((string) $r->json('message', ''));
    }

    public function changedOrders(?string $cursor, ?string $since): Result
    {
        [$from, $next, $seen] = array_pad(explode('|', $cursor ?? ($since ?? now()->subDay()->toIso8601ZuluString()).'||'), 3, '');
        // Wix ignores the filter when a cursor is sent.
        $r = $this->call('orders', 'POST', '/orders/search', ['search' => $next !== '' ? ['cursorPaging' => ['limit' => 50, 'cursor' => $next]]
            : ['filter' => ['updatedDate' => ['$gte' => $from], 'status' => ['$in' => ['APPROVED', 'CANCELED']]], 'sort' => [['fieldName' => 'updatedDate', 'order' => 'ASC']], 'cursorPaging' => ['limit' => 50]]]);
        if (! $r->ok()) {
            return $r->failure((string) $r->json('message', ''));
        }
        $list = $r->json('orders') ?? [];
        $last = $list ? end($list)['updatedDate'] : ($seen ?: $from);
        $more = (bool) $r->json('metadata.hasNext') && $r->json('metadata.cursors.next');

        return Result::ok(['orders' => array_map(self::normalise(...), $list), 'more' => $more, 'cursor' => $more ? $from.'|'.$r->json('metadata.cursors.next').'|'.$last : $last.'||'], $r->requestId);
    }

    public function order(string $externalId): Result
    {
        $r = $this->call('order', 'GET', '/orders/'.rawurlencode($externalId));

        return $r->ok() ? Result::ok(['order' => self::normalise($r->json('order'))], $r->requestId) : ($r->status === 404 ? Result::refused('not_found', 'Wix has no such order.', $r->requestId) : $r->failure());
    }

    public static function normalise(array $o): array
    {
        $m = fn (string $k) => self::minor(data_get($o, "$k.amount", 0));
        $total = $m('priceSummary.total');
        $offline = collect($o['lineItems'] ?? [])->contains(fn ($i) => ($i['paymentOption'] ?? '') === 'FULL_PAYMENT_OFFLINE');
        // Wix does not name the payment method here. An approved order that is not paid is an offline payment, which can be cash or a bank transfer.
        $due = in_array($o['paymentStatus'] ?? '', ['NOT_PAID', 'PENDING_MERCHANT', 'PARTIALLY_PAID'], true);
        $open = $due ? min($total, self::minor(data_get($o, 'balanceSummary.balance.amount', $total / 100))) : 0;
        $addr = function (?array $a) use ($o) {
            if (empty($a['address'])) {
                return null;
            }
            $x = $a['address'];
            $c = $a['contactDetails'] ?? [];
            $country = $x['country'] ?? 'IN';
            $state = $x['subdivision'] ?? null;

            return ['name' => trim(($c['firstName'] ?? '').' '.($c['lastName'] ?? '')) ?: 'Customer', 'phone' => $c['phone'] ?? null, 'email' => $o['buyerInfo']['email'] ?? null,
                'line1' => ($x['addressLine'] ?? '') ?: (trim(data_get($x, 'streetAddress.number', '').' '.data_get($x, 'streetAddress.name', '')) ?: '-'), 'line2' => $x['addressLine2'] ?? null, 'city' => $x['city'] ?? null,
                'state' => IndianStates::name($state && str_contains($state, '-') ? substr(strrchr($state, '-'), 1) : $state, $country), 'postal_code' => preg_replace('/\s+/', '', (string) ($x['postalCode'] ?? '')), 'country' => $country];
        };
        $ship = $addr(data_get($o, 'shippingInfo.logistics.shippingDestination'));
        $bill = $addr($o['billingInfo'] ?? null);

        return [
            'external_order_id' => $o['id'], 'order_number' => '#'.$o['number'], 'placed_at' => $o['purchasedDate'] ?? $o['createdDate'], 'source_updated_at' => $o['updatedDate'], 'source_version' => $o['updatedDate'], 'cancelled_at' => $o['status'] === 'CANCELED' ? $o['updatedDate'] : null,
            'currency' => $o['currency'] ?? 'INR', 'payment_method' => $open <= 0 ? 'prepaid' : ($open < $total ? 'partial_cod' : 'cod'), 'cod_amount_minor' => max(0, $open), 'payment_status' => match ($o['paymentStatus'] ?? '') {
                'PAID' => 'paid', 'PARTIALLY_PAID' => 'partially_paid', 'PARTIALLY_REFUNDED', 'FULLY_REFUNDED' => 'refunded', default => 'pending'
            },
            'subtotal_minor' => $m('priceSummary.subtotal'), 'discount_minor' => $m('priceSummary.discount'), 'shipping_minor' => $m('priceSummary.shipping'), 'tax_minor' => $m('priceSummary.tax'), 'total_minor' => $total, 'tags' => [], 'notes' => $o['buyerNote'] ?? null,
            'shipping_address' => $ship ?? $bill, 'billing_address' => $bill,
            'items' => array_values(array_map(fn ($i) => ['external_item_id' => $i['id'], 'external_product_id' => data_get($i, 'catalogReference.catalogItemId'), 'external_variant_id' => data_get($i, 'catalogReference.options.variantId'), 'sku' => data_get($i, 'physicalProperties.sku') ?: null,
                'name' => data_get($i, 'productName.original', 'Item'), 'quantity' => (int) $i['quantity'], 'cancelled_quantity' => (int) ($i['refundQuantity'] ?? 0), 'unit_price_minor' => self::minor(data_get($i, 'price.amount', 0)), 'discount_minor' => self::minor(data_get($i, 'totalDiscount.amount', 0)),
                'tax_minor' => self::minor(data_get($i, 'taxInfo.taxAmount.amount', 0)), 'total_minor' => self::minor(data_get($i, 'totalPriceAfterTax.amount', 0))],
                array_filter($o['lineItems'] ?? [], fn ($i) => $i['quantity'] > 0 && in_array(data_get($i, 'itemType.preset', 'PHYSICAL'), ['PHYSICAL', 'UNRECOGNISED'], true) && data_get($i, 'physicalProperties.shippable', true)))),
            'payment_unsure' => $open > 0 && ! $offline,
            'hold_reason' => $open > 0 && ! $offline ? 'Not paid in Wix. Check if it is cash on delivery.' : null,
        ];
    }

    public function fulfil(array $f): Result
    {
        $r = $this->call('fulfil', 'POST', '/fulfillments/orders/'.rawurlencode($f['external_order_id']).'/create-fulfillment', ['fulfillment' => ['lineItems' => array_map(fn ($i) => ['id' => $i['external_item_id'], 'quantity' => $i['quantity']], $f['items']),
            'trackingInfo' => array_filter(['trackingNumber' => mb_substr(implode(', ', $f['awbs']), 0, 100), 'shippingProvider' => $f['courier'], 'trackingLink' => $f['tracking_url']])]]);
        if ($r->status === 409 && str_contains($r->body, 'TRACKING_NUMBER_ALREADY_EXISTS')) {
            return Result::refused('nothing_to_fulfil', 'Wix has this tracking number already.', $r->requestId);
        }

        return $r->ok() ? Result::ok(['external_ref' => $r->json('fulfillmentId')], $r->requestId) : $r->failure((string) $r->json('message', ''));
    }

    public function registerWebhooks(string $url, string $secret): Result
    {
        return Result::unavailable('Wix sends webhooks only to published Wix apps.');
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
        return 'Wix sends webhooks only to published Wix apps. Auxoraship checks for changed orders every 5 minutes.';
    }
}
