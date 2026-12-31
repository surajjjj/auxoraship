<?php

namespace Tests\Feature;

use App\Models\IntegrationAccount;
use App\Models\ProviderRequest;
use App\Modules\Connectors\Registry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The other stores and marketplaces, with answers in the shape of their documents. No real call is made. */
class MoreStoresTest extends TestCase
{
    /** @var list<Request> */
    private array $sent = [];

    private function connect(string $code, array $credentials, \Closure $answer): array
    {
        $this->company();
        $this->warehouse();
        Http::fake(function (Request $r) use ($answer) {
            $this->sent[] = $r;
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $a = $answer($r->method().' '.parse_url($r->url(), PHP_URL_PATH), $r, $q);

            return is_array($a) ? Http::response($a) : ($a ?? Http::response(['message' => 'no answer for '.$r->url()], 404));
        });
        $a = $this->post_('integrations', ['connector_code' => $code, 'label' => $code, 'environment' => 'live', 'credentials' => $credentials])->assertCreated()->json();
        $this->assertSame('active', $a['status'], json_encode($a));
        $this->sync($a);

        return $a;
    }

    private function sync(array $a): void
    {
        $this->post_("integrations/{$a['id']}/sync")->assertStatus(202);
        $run = $this->get_("integrations/{$a['id']}")->json('syncs.0') ?? [];
        $this->assertNull($run['error'] ?? null, json_encode($run));
    }

    private function orders(): array
    {
        return collect($this->get_('orders')->assertOk()->json('data'))->keyBy('external_order_id')->all();
    }

    private function fulfil(array $a, string $order, array $items, string $courier = 'Delhivery'): object
    {
        return $this->inside(fn () => Registry::channel(IntegrationAccount::find($a['id']))->fulfil(['external_order_id' => $order, 'items' => $items, 'awbs' => ['AWB123'], 'courier' => $courier, 'tracking_url' => 'https://t.example.com/AWB123', 'complete' => true]));
    }

    private function last(string $part): Request
    {
        $r = array_values(array_filter($this->sent, fn ($r) => str_contains($r->method().' '.$r->url(), $part)));
        $this->assertNotEmpty($r, "No call to $part");

        return end($r);
    }

    public function test_magento(): void
    {
        $address = ['firstname' => 'Meera', 'lastname' => 'Nair', 'street' => ['Flat 4, Sea View', 'Carter Road'], 'city' => 'Mumbai', 'region' => 'Maharashtra', 'postcode' => '400 050', 'country_id' => 'IN', 'telephone' => '9876543210', 'email' => 'm@example.com'];
        $o = ['entity_id' => 12, 'increment_id' => '000000012', 'state' => 'new', 'status' => 'pending', 'created_at' => now()->subHour()->format('Y-m-d H:i:s'), 'updated_at' => now()->subMinutes(9)->format('Y-m-d H:i:s'), 'order_currency_code' => 'INR', 'grand_total' => 1050, 'total_due' => 1050, 'subtotal_incl_tax' => 1000,
            'discount_amount' => 0, 'shipping_incl_tax' => 50, 'tax_amount' => 48, 'billing_address' => $address, 'payment' => ['method' => 'cashondelivery'], 'extension_attributes' => ['shipping_assignments' => [['shipping' => ['address' => $address]]]],
            'items' => [['item_id' => 31, 'product_id' => 5, 'product_type' => 'configurable', 'sku' => 'TEE-M', 'name' => 'Cotton tee', 'qty_ordered' => 2, 'price_incl_tax' => 500, 'row_total_incl_tax' => 1000], ['item_id' => 32, 'parent_item_id' => 31, 'product_type' => 'simple', 'sku' => 'TEE-M', 'name' => 'Cotton tee', 'qty_ordered' => 2]]];
        $a = $this->connect('magento', ['url' => 'https://shop.example.com/', 'token' => 'tok-1'], fn ($p) => match (true) {
            str_ends_with($p, '/ship') => Http::response('"44"'), str_contains($p, '/orders') => ['items' => [$o, ['entity_id' => 13, 'increment_id' => '13', 'state' => 'pending_payment'] + $o], 'total_count' => 2], default => null
        });
        $got = $this->orders();
        $this->assertCount(1, $got);
        $this->assertSame(['cod', 105000, 'ready', '400050', 1], [$got['12']['payment_method'], $got['12']['cod_amount_minor'], $got['12']['status'], $got['12']['shipping_address']['postal_code'], count($got['12']['items'])]);
        $r = $this->last('GET https://shop.example.com/rest/V1/orders?');
        $this->assertSame('Bearer tok-1', $r->header('Authorization')[0]);
        $this->assertStringContainsString('searchCriteria%5Bfilter_groups%5D%5B0%5D%5Bfilters%5D%5B0%5D%5Bfield%5D=updated_at', $r->url());
        $f = $this->fulfil($a, '12', [['external_item_id' => '31', 'quantity' => 2]]);
        $this->assertSame(['ok', '44'], [$f->status, $f->data['external_ref']]);
        $this->assertSame([['order_item_id' => 31, 'qty' => 2]], $this->last('/order/12/ship')['items']);
    }

    public function test_bigcommerce(): void
    {
        $addr = ['first_name' => 'Meera', 'last_name' => 'Nair', 'street_1' => 'Flat 4, Sea View', 'street_2' => '', 'city' => 'Mumbai', 'state' => 'Maharashtra', 'zip' => '400050', 'country_iso2' => 'IN', 'phone' => '9876543210', 'email' => 'm@example.com'];
        $o = ['id' => 118, 'status_id' => 11, 'date_created' => now()->subHour()->toRfc2822String(), 'date_modified' => now()->subMinutes(5)->toRfc2822String(), 'payment_method' => 'Cash on Delivery', 'payment_status' => '', 'subtotal_inc_tax' => '1000.0000', 'total_inc_tax' => '1000.0000', 'total_tax' => '0.0000', 'discount_amount' => '0', 'shipping_cost_inc_tax' => '0', 'currency_code' => 'INR', 'customer_message' => '', 'order_is_digital' => false, 'billing_address' => $addr];
        $a = $this->connect('bigcommerce', ['store_hash' => 'abc12', 'token' => 'bc-token'], fn ($p) => match (true) {
            str_ends_with($p, 'POST /stores/abc12/v3/hooks') => ['data' => ['id' => 7]], str_ends_with($p, '/shipments') => Http::response(['id' => 9], 201), str_ends_with($p, '/shipping_addresses') => [['id' => 3] + $addr],
            str_ends_with($p, '/products') => [['id' => 21, 'order_address_id' => 3, 'product_id' => 5, 'variant_id' => 6, 'name' => 'Cotton tee', 'sku' => 'TEE-M', 'type' => 'physical', 'quantity' => 2, 'quantity_refunded' => 0, 'price_inc_tax' => '500', 'total_inc_tax' => '1000', 'total_tax' => '0']],
            str_ends_with($p, '/orders/118') => $o, str_ends_with($p, '/v2/orders') => [$o, ['id' => 119, 'status_id' => 0] + $o], default => null
        });
        $got = $this->orders();
        $this->assertCount(1, $got);
        $this->assertSame(['cod', 100000, 'ready'], [$got['118']['payment_method'], $got['118']['total_minor'], $got['118']['status']]);
        $hook = $this->last('/v3/hooks');
        $this->assertStringContainsString('/hooks/', $hook['destination']);
        $body = json_encode(['scope' => 'store/order/updated', 'hash' => 'h1', 'data' => ['type' => 'order', 'id' => 118]]);
        $path = parse_url($hook['destination'], PHP_URL_PATH);
        $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_TOKEN' => 'wrong'], $body)->assertStatus(401);
        $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_TOKEN' => $hook['headers']['X-Webhook-Token']], $body)->assertSuccessful();
        $this->last('GET https://api.bigcommerce.com/stores/abc12/v2/orders/118');
        $this->assertSame('ok', $this->fulfil($a, '118', [['external_item_id' => '21', 'quantity' => 2]])->status);
        $s = $this->last('/shipments');
        $this->assertSame([3, 'AWB123', [['order_product_id' => 21, 'quantity' => 2]]], [$s['order_address_id'], $s['tracking_number'], $s['items']]);
    }

    public function test_prestashop(): void
    {
        $t = now('Asia/Kolkata');
        $o = ['id' => 5, 'id_address_delivery' => '8', 'id_address_invoice' => '8', 'id_currency' => '1', 'id_customer' => '2', 'current_state' => '13', 'module' => 'ps_cashondelivery', 'valid' => '0', 'date_add' => $t->copy()->subHour()->format('Y-m-d H:i:s'), 'date_upd' => $t->copy()->subMinutes(4)->format('Y-m-d H:i:s'), 'reference' => 'XKBKNABJK', 'payment' => 'Cash on delivery',
            'total_paid_tax_incl' => '1050.000000', 'total_paid_tax_excl' => '1000.000000', 'total_products_wt' => '1000.000000', 'total_shipping_tax_incl' => '50.000000', 'total_discounts_tax_incl' => '0.000000', 'note' => '',
            'associations' => ['order_rows' => [['id' => '15', 'product_id' => '1', 'product_attribute_id' => '2', 'product_quantity' => '2', 'product_name' => 'Cotton tee', 'product_reference' => 'TEE-M', 'unit_price_tax_incl' => '500.000000', 'unit_price_tax_excl' => '476.190476']]]];
        $a = $this->connect('prestashop', ['url' => 'https://shop.example.com', 'key' => 'PSKEY', 'shipped_state' => '4'], fn ($p, $r) => match (true) {
            str_contains($p, 'PATCH ') || str_contains($p, 'POST ') => Http::response('{}', 200), str_contains($p, 'order_carriers') => ['order_carriers' => [['id' => 6]]], str_contains($p, 'order_states') => ['order_state' => ['id' => 13, 'template' => 'cashondelivery']], str_contains($p, 'customers') => ['customer' => ['email' => 'm@example.com']],
            str_contains($p, 'addresses') => ['address' => ['id_country' => '110', 'id_state' => '340', 'firstname' => 'Meera', 'lastname' => 'Nair', 'address1' => 'Flat 4, Sea View', 'address2' => '', 'postcode' => '400050', 'city' => 'Mumbai', 'phone' => '9876543210', 'phone_mobile' => '']], str_contains($p, 'countries') => ['country' => ['iso_code' => 'IN']],
            str_contains($p, 'states') => ['state' => ['name' => 'Maharashtra']], str_contains($p, 'currencies') => ['currency' => ['iso_code' => 'INR']], str_contains($p, '/orders') => ['orders' => [$o, ['id' => 6, 'module' => 'ps_checkout'] + $o]], default => null
        });
        $got = $this->orders();
        $this->assertCount(1, $got);
        $this->assertSame(['XKBKNABJK', 'cod', 105000, 'ready', 'Maharashtra'], [$got['5']['order_number'], $got['5']['payment_method'], $got['5']['total_minor'], $got['5']['status'], $got['5']['shipping_address']['state']]);
        $this->assertEqualsWithDelta(now()->subHour()->timestamp, strtotime($got['5']['placed_at']), 5);
        $this->assertSame('ok', $this->fulfil($a, '5', [['external_item_id' => '15', 'quantity' => 2]])->status);
        $this->assertSame('AWB123', (string) simplexml_load_string($this->last('PATCH ')->body())->order_carrier->tracking_number);
        $this->assertSame('4', (string) simplexml_load_string($this->last('POST https://shop.example.com/api/order_histories')->body())->order_history->id_order_state);
    }

    public function test_wix_keeps_an_unclear_payment_on_hold(): void
    {
        $o = ['id' => 'w-1', 'number' => '10001', 'createdDate' => now()->subHour()->toIso8601ZuluString(), 'updatedDate' => now()->subMinutes(5)->toIso8601ZuluString('millisecond'), 'status' => 'APPROVED', 'paymentStatus' => 'NOT_PAID', 'currency' => 'INR', 'buyerInfo' => ['email' => 'm@example.com'],
            'priceSummary' => ['subtotal' => ['amount' => '1000.00'], 'total' => ['amount' => '1000.00']], 'balanceSummary' => ['balance' => ['amount' => '1000.00']],
            'shippingInfo' => ['logistics' => ['shippingDestination' => ['address' => ['country' => 'IN', 'subdivision' => 'IN-MH', 'city' => 'Mumbai', 'postalCode' => '400050', 'addressLine' => 'Flat 4, Sea View'], 'contactDetails' => ['firstName' => 'Meera', 'lastName' => 'Nair', 'phone' => '9876543210']]]],
            'lineItems' => [['id' => 'l-1', 'productName' => ['original' => 'Cotton tee'], 'quantity' => 2, 'price' => ['amount' => '500.00'], 'totalPriceAfterTax' => ['amount' => '1000.00'], 'itemType' => ['preset' => 'PHYSICAL'], 'physicalProperties' => ['sku' => 'TEE-M', 'shippable' => true]]]];
        $a = $this->connect('wix', ['api_key' => 'wix-key', 'site_id' => 'site-1'], function ($p) use (&$o) {
            return str_contains($p, 'create-fulfillment') ? ['fulfillmentId' => 'f-1'] : ['orders' => [$o], 'metadata' => ['hasNext' => false, 'cursors' => []]];
        });
        $got = $this->orders()['w-1'];
        $this->assertSame(['cod', 100000, 'on_hold', 'Maharashtra'], [$got['payment_method'], $got['cod_amount_minor'], $got['status'], $got['shipping_address']['state']]);
        $this->assertSame('site-1', $this->last('/orders/search')->header('wix-site-id')[0]);
        // A person says it is prepaid. A later change in Wix must not turn it back into cash on delivery.
        $this->call_('PATCH', "orders/{$got['id']}", ['cod_amount_minor' => 0])->assertOk();
        $this->post_("orders/{$got['id']}/release")->assertOk();
        $o['updatedDate'] = now()->addSecond()->toIso8601ZuluString('millisecond');
        $this->sync($a);
        $again = $this->orders()['w-1'];
        $this->assertSame(['prepaid', 0, 'ready'], [$again['payment_method'], $again['cod_amount_minor'], $again['status']]);
        $this->assertSame('f-1', $this->fulfil($a, 'w-1', [['external_item_id' => 'l-1', 'quantity' => 2]])->data['external_ref']);
    }

    public function test_amazon_marketplace(): void
    {
        $o = ['orderId' => '171-1234567-1234567', 'createdTime' => now()->subHour()->toIso8601ZuluString(), 'lastUpdatedTime' => now()->subMinutes(5)->toIso8601ZuluString(), 'programs' => ['PRIME'], 'buyer' => ['buyerEmail' => 'x@marketplace.amazon.in'],
            'recipient' => ['deliveryAddress' => ['name' => 'Meera Nair', 'addressLine1' => 'Flat 4, Sea View', 'city' => 'MUMBAI', 'stateOrRegion' => 'MAHARASHTRA', 'postalCode' => '400050', 'countryCode' => 'IN', 'phone' => '9876543210']],
            'proceeds' => ['grandTotal' => ['amount' => '1000.00', 'currencyCode' => 'INR']], 'payment' => ['paymentExecutions' => [['paymentMethod' => 'CashOnDelivery', 'paymentAmount' => ['amount' => '1000.00', 'currencyCode' => 'INR']]]], 'fulfillment' => ['fulfillmentStatus' => 'UNSHIPPED'],
            'orderItems' => [['orderItemId' => '6871', 'quantityOrdered' => 2, 'product' => ['asin' => 'B0', 'title' => 'Cotton tee', 'sellerSku' => 'TEE-M'], 'proceeds' => ['breakdowns' => [['type' => 'ITEM', 'subtotal' => ['amount' => '1000.00', 'currencyCode' => 'INR']]]]]]];
        $a = $this->connect('amazon_seller', ['client_id' => 'cid', 'client_secret' => 'cs', 'refresh_token' => 'rt'], fn ($p, $r, $q) => match (true) {
            str_contains($p, 'o2/token') => ['access_token' => 'lwa', 'expires_in' => 3600], str_contains($p, 'shipmentConfirmation') => Http::response('', 204),
            str_contains($p, '/orders') => empty($q['paginationToken']) ? ['orders' => [$o], 'pagination' => ['nextToken' => 'p2']] : ['orders' => [['orderId' => '171-2', 'fulfillment' => ['fulfillmentStatus' => 'CANCELLED']] + $o]], default => null
        });
        $got = $this->orders();
        $this->assertCount(2, $got);
        $this->assertSame(['cod', 100000, 'ready', 'cancelled'], [$got['171-1234567-1234567']['payment_method'], $got['171-1234567-1234567']['cod_amount_minor'], $got['171-1234567-1234567']['status'], $got['171-2']['status']]);
        $this->assertSame('lwa', $this->last('GET https://sellingpartnerapi-eu')->header('x-amz-access-token')[0]);
        $this->assertSame('ok', $this->fulfil($a, '171-1234567-1234567', [['external_item_id' => '6871', 'quantity' => 2]])->status);
        $this->assertSame(['Other', 'Delhivery', 'AWB123'], array_values(array_intersect_key($this->last('shipmentConfirmation')['packageDetail'], array_flip(['carrierCode', 'carrierName', 'trackingNumber']))));
        // Buyer details never reach the log of provider calls.
        $this->inside(fn () => $this->assertStringNotContainsString('Sea View', ProviderRequest::all()->toJson()));
    }

    public function test_flipkart_self_ship(): void
    {
        $line = ['orderItemId' => '1191', 'orderId' => 'OD119', 'sku' => 'TEE-M', 'fsn' => 'F1', 'title' => 'Cotton tee', 'quantity' => 1, 'orderDate' => now('Asia/Kolkata')->subHour()->toIso8601String(), 'status' => 'APPROVED', 'priceComponents' => ['sellingPrice' => 1000, 'totalPrice' => 1000, 'shippingCharge' => 0]];
        $ship = ['shipmentId' => 's-1', 'updatedAt' => now('Asia/Kolkata')->toIso8601String(), 'hold' => false, 'locationId' => 'LOC1', 'orderItems' => [$line]];
        $a = $this->connect('flipkart', ['app_id' => 'app', 'app_secret' => 'sec'], fn ($p, $r) => match (true) {
            str_contains($p, 'oauth') => ['access_token' => 'fk', 'expires_in' => 5000000], str_contains($p, 'vendors') => ['vendors' => [['name' => 'Delhivery', 'vendorCode' => 'DLV']]], str_contains($p, 'selfShip/dispatch') => ['shipments' => [['shipmentId' => 's-1', 'processingStatus' => 'SUCCESS']]],
            str_contains($p, 'filter') => ['hasMore' => false, 'shipments' => $r['filter']['type'] === 'preDispatch' ? [$ship, ['shipmentId' => 's-2', 'orderItems' => [['orderItemId' => '1192', 'paymentType' => 'COD'] + $line]] + $ship] : []],
            str_contains($p, '/v3/shipments/') => ['shipments' => array_map(fn ($id) => ['shipmentId' => $id, 'locationId' => 'LOC1', 'deliveryAddress' => ['firstName' => 'Meera', 'lastName' => 'Nair', 'addressLine1' => 'Flat 4, Sea View', 'city' => 'Mumbai', 'state' => 'Maharashtra', 'pincode' => '400050', 'contactNumber' => '9876543210'],
                'sellerAddress' => ['addressLine1' => 'Unit 1', 'city' => 'Pune', 'state' => 'Maharashtra', 'pincode' => '411001']], explode(',', basename($p)))], default => null
        });
        $got = $this->orders();
        $this->assertSame(['on_hold', 'ready', 'cod', 100000], [$got['s-1']['status'], $got['s-2']['status'], $got['s-2']['payment_method'], $got['s-2']['cod_amount_minor']]);
        $this->assertSame('ok', $this->fulfil($a, 's-2', [['external_item_id' => '1192', 'quantity' => 1]])->status);
        $this->assertSame('DLV', $this->last('selfShip/dispatch')['shipments'][0]['deliveryPartnerCode']);
        $this->assertSame('courier_not_allowed', $this->fulfil($a, 's-2', [['external_item_id' => '1192', 'quantity' => 1]], 'Shadowfax')->code);
    }

    public function test_opencart_extension(): void
    {
        $o = json_decode(file_get_contents(base_path('tests/fixtures/opencart-order.json')), true);
        $o['added'] = $o['modified'] = time() - 60;
        $a = $this->connect('opencart', ['url' => 'https://shop.example.com', 'key' => 'oc-key'], fn ($p, $r, $q) => match (substr(strrchr($q['route'] ?? '', '.'), 1)) {
            'check' => ['ok' => true, 'store' => 'Your Store'], 'connect', 'ship' => ['ok' => true], 'orders' => ['orders' => [$o], 'more' => false], 'order' => ['order' => $o], default => null
        });
        $got = $this->orders()['901'];
        $this->assertSame(['cod', 123000, 'ready', 'Asha Rao & Sons'], [$got['payment_method'], $got['cod_amount_minor'], $got['status'], $got['shipping_address']['name']]);
        $hook = $this->last('auxoraship.connect');
        $body = json_encode(['order_id' => 901, 'id' => 'e1']);
        $path = parse_url($hook['url'], PHP_URL_PATH);
        $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_AUXORASHIP_SIGNATURE' => 'bad'], $body)->assertStatus(401);
        $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_AUXORASHIP_SIGNATURE' => hash_hmac('sha256', $body, $hook['secret'])], $body)->assertSuccessful();
        $this->last('auxoraship.order');
        $this->assertSame('ok', $this->fulfil($a, '901', [['external_item_id' => '1', 'quantity' => 2]])->status);
        $this->assertSame('AWB123', $this->last('auxoraship.ship')['tracking_number']);
    }
}
