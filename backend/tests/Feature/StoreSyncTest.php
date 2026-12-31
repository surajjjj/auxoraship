<?php

namespace Tests\Feature;

use App\Models\Awb;
use App\Models\CourierService;
use App\Models\IntegrationAccount;
use App\Models\InventoryReservation;
use App\Models\Package;
use App\Models\ProviderRequest;
use App\Models\Shipment;
use App\Modules\Connectors\Custom\OwnStore;
use App\Modules\Connectors\Registry;
use App\Modules\Orders\ChannelSync;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StoreSyncTest extends TestCase
{
    private array $orders = [];

    private array $mutations = [];

    private static function money($v): array
    {
        return ['shopMoney' => ['amount' => (string) $v]];
    }

    private static function shopifyOrder(int $id, array $d = []): array
    {
        $a = ['name' => 'Meera Nair', 'phone' => '+91 98765 43210', 'address1' => 'Flat 4, Sea View', 'address2' => 'Carter Road', 'city' => 'Mumbai', 'province' => 'Maharashtra', 'zip' => '400050', 'countryCodeV2' => 'IN'];

        return $d + ['id' => "gid://shopify/Order/$id", 'legacyResourceId' => (string) $id, 'name' => "#$id", 'createdAt' => now()->subHour()->toIso8601ZuluString(), 'updatedAt' => now()->subMinutes(30)->toIso8601ZuluString(), 'cancelledAt' => null, 'displayFinancialStatus' => 'PENDING', 'currencyCode' => 'INR', 'taxesIncluded' => true, 'email' => 'm@example.com', 'phone' => null, 'tags' => [], 'note' => null, 'paymentGatewayNames' => ['cash_on_delivery'],
            'subtotalPriceSet' => self::money(1000), 'totalDiscountsSet' => self::money(0), 'totalShippingPriceSet' => self::money(0), 'totalTaxSet' => self::money(47.62), 'currentTotalPriceSet' => self::money(1000), 'totalOutstandingSet' => self::money(1000), 'shippingAddress' => $a, 'billingAddress' => $a,
            'lineItems' => ['nodes' => [['id' => "gid://shopify/LineItem/{$id}1", 'name' => 'Cotton tee', 'sku' => 'TEE-M', 'quantity' => 2, 'currentQuantity' => 2, 'requiresShipping' => true, 'originalUnitPriceSet' => self::money(500), 'discountedTotalSet' => self::money(1000), 'taxLines' => [], 'product' => null, 'variant' => null]]]];
    }

    private function shopify(): array
    {
        $this->company();
        $this->warehouse();
        Http::fake(function (Request $r) {
            if (str_contains($r->url(), 'oauth/access_token')) {
                return Http::response(['access_token' => 'shpat_x', 'expires_in' => 86399]);
            }
            $sent = json_decode($r->body(), true);
            $q = $sent['query'];
            $data = match (true) {
                str_contains($q, 'currentAppInstallation') => ['shop' => ['name' => 'Asha', 'myshopifyDomain' => 'asha.myshopify.com'], 'currentAppInstallation' => ['accessScopes' => [['handle' => 'read_orders'], ['handle' => 'write_merchant_managed_fulfillment_orders']]]],
                str_contains($q, 'webhookSubscriptionCreate') => ['webhookSubscriptionCreate' => ['webhookSubscription' => ['id' => 'x'], 'userErrors' => []]],
                str_contains($q, 'orders(first') => ['orders' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => array_values($this->orders)]],
                str_contains($q, 'fulfillmentOrders(first') => ['order' => ['fulfillmentOrders' => ['nodes' => [['id' => 'gid://shopify/FulfillmentOrder/1', 'status' => 'OPEN', 'lineItems' => ['nodes' => [['id' => 'gid://shopify/FulfillmentOrderLineItem/1', 'remainingQuantity' => 2, 'lineItem' => ['id' => 'gid://shopify/LineItem/50011']]]]]]]]],
                str_contains($q, 'fulfillmentCreate') => ['fulfillmentCreate' => ['fulfillment' => ['id' => 'gid://shopify/Fulfillment/9'], 'userErrors' => []]],
                str_contains($q, 'order(id') => ['order' => $this->orders[basename($sent['variables']['id'])] ?? null],
            };
            if (str_contains($q, 'fulfillmentCreate')) {
                $this->mutations[] = $sent['variables'];
            }

            return Http::response(['data' => $data]);
        });
        $a = $this->post_('integrations', ['connector_code' => 'shopify', 'label' => 'Asha Shopify', 'environment' => 'live', 'credentials' => ['shop' => 'asha.myshopify.com', 'client_id' => 'cid', 'client_secret' => 'csecret']])->assertCreated()->json();
        $this->assertSame('active', $a['status'], (string) $a['last_error']);

        return $a;
    }

    public function test_shopify_orders_are_pulled_once_updated_and_cancelled(): void
    {
        $a = $this->shopify();
        $this->orders = [5001 => self::shopifyOrder(5001), 5002 => self::shopifyOrder(5002, ['displayFinancialStatus' => 'PAID', 'totalOutstandingSet' => self::money(0)])];
        $this->post_("integrations/{$a['id']}/sync")->assertStatus(202);
        $this->post_("integrations/{$a['id']}/sync")->assertStatus(202);
        $l = collect($this->get_('orders')->json('data'))->keyBy('external_order_id');
        $this->assertCount(2, $l);
        $this->assertSame(['cod', 100000, 'ready'], [$l['5001']['payment_method'], $l['5001']['cod_amount_minor'], $l['5001']['status']]);
        $this->assertSame(['prepaid', 0], [$l['5002']['payment_method'], $l['5002']['cod_amount_minor']]);
        $this->orders[5001] = self::shopifyOrder(5001, ['cancelledAt' => now()->toIso8601ZuluString(), 'updatedAt' => now()->toIso8601ZuluString()]);
        $this->post_("integrations/{$a['id']}/sync");
        $this->assertSame('cancelled', $this->get_("orders/{$l['5001']['id']}")->json('status'));
        $this->assertSame('succeeded', $this->get_("integrations/{$a['id']}")->json('syncs.0.status'));
    }

    public function test_shopify_webhook_reads_the_order_again_and_ignores_forgeries(): void
    {
        $a = $this->shopify();
        $this->orders = [5001 => self::shopifyOrder(5001)];
        $path = parse_url($this->get_("integrations/{$a['id']}")->json('webhook_url'), PHP_URL_PATH);
        $body = json_encode(['id' => 5001, 'total_price' => '1.00']);
        $send = fn (string $sig, string $event = 'e1') => $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SHOPIFY_HMAC_SHA256' => $sig, 'HTTP_X_SHOPIFY_EVENT_ID' => $event, 'HTTP_X_SHOPIFY_TOPIC' => 'orders/create'], $body);
        $send('forged')->assertUnauthorized();
        $this->assertSame([], $this->get_('orders')->json('data'));
        $good = base64_encode(hash_hmac('sha256', $body, 'csecret', true));
        $send($good)->assertOk();
        $send($good)->assertOk();
        $send($good, 'e2')->assertOk();
        $o = $this->get_('orders')->json('data');
        $this->assertCount(1, $o);
        $this->assertSame(100000, $o[0]['total_minor'], 'The amount comes from the store, not from the message.');
    }

    public function test_test_courier_is_refused_for_store_orders_and_tracking_goes_back(): void
    {
        $a = $this->shopify();
        $this->addTestCourier();
        $this->orders = [5001 => self::shopifyOrder(5001)];
        $this->post_("integrations/{$a['id']}/sync");
        $o = $this->get_('orders')->json('data.0');
        $this->post_('shipments', ['order_id' => $o['id']])->assertStatus(409);
        $svc = $this->get_('courier-services')->json('data.0.id');
        $this->post_('shipments', ['order_id' => $o['id'], 'courier_service_id' => $svc, 'override_reason' => 'x'])->assertStatus(409);
        $s = $this->post_('shipments', ['order_id' => $o['id'], 'book' => false])->assertStatus(202)->json();
        $this->inside(function () use ($s, $svc, $a) {
            $x = Shipment::find($s['id']);
            $x->update(['courier_service_id' => $svc, 'status' => 'booked', 'provider_confirmed_at' => now()]);
            $p = Package::where('shipment_id', $x->id)->first();
            $log = ProviderRequest::create(['integration_account_id' => $a['id'], 'operation' => 'book', 'method' => 'POST', 'url' => 'https://x']);
            Awb::create(['shipment_id' => $x->id, 'package_id' => $p->id, 'integration_account_id' => CourierService::find($svc)->integration_account_id, 'awb_number' => 'AWB123456', 'is_primary' => true, 'status' => 'assigned', 'source' => 'booking_response', 'provider_request_id' => $log->id]);
            $this->assertTrue(ChannelSync::pushTracking($x)->isOk());
        });
        $this->assertSame(['AWB123456'], $this->mutations[0]['f']['trackingInfo']['numbers']);
        $this->assertSame(2, $this->mutations[0]['f']['lineItemsByFulfillmentOrder'][0]['fulfillmentOrderLineItems'][0]['quantity']);
    }

    public function test_woocommerce(): void
    {
        $this->company();
        $this->warehouse();
        $wc = ['id' => 77, 'number' => '77', 'status' => 'processing', 'currency' => 'INR', 'date_created_gmt' => now()->subHour()->format('Y-m-d\TH:i:s'), 'date_modified_gmt' => now()->subMinutes(20)->format('Y-m-d\TH:i:s'), 'date_paid_gmt' => null, 'total' => '1000.00', 'discount_total' => '0.00', 'shipping_total' => '0.00', 'shipping_tax' => '0.00', 'total_tax' => '0.00', 'payment_method' => 'cod', 'customer_note' => '',
            'billing' => ['first_name' => 'Meera', 'last_name' => 'Nair', 'company' => '', 'address_1' => 'Flat 4, Sea View', 'address_2' => '', 'city' => 'Mumbai', 'state' => 'MH', 'postcode' => '400050', 'country' => 'IN', 'email' => 'm@example.com', 'phone' => '9876543210'], 'shipping' => ['first_name' => '', 'last_name' => '', 'address_1' => '', 'address_2' => '', 'city' => '', 'state' => '', 'postcode' => '', 'country' => ''],
            'line_items' => [['id' => 5, 'name' => 'Cotton tee', 'product_id' => 1, 'variation_id' => 0, 'quantity' => 2, 'sku' => 'TEE-M', 'price' => 500, 'subtotal' => '1000.00', 'subtotal_tax' => '0.00', 'total' => '1000.00', 'total_tax' => '0.00']], 'refunds' => [], 'fee_lines' => [], 'coupon_lines' => [], 'meta_data' => []];
        Http::fake(fn (Request $r) => match (true) {
            str_contains($r->url(), 'webhooks') => Http::response($r->method() === 'GET' ? [] : ['id' => 1], $r->method() === 'GET' ? 200 : 201),
            (bool) preg_match('#orders/77#', $r->url()) => Http::response($wc),
            str_contains($r->url(), '/orders') => Http::response([$wc], 200, ['X-WP-TotalPages' => '1', 'X-WP-Total' => '1']),
            default => Http::response(['environment' => ['version' => '10.0']]),
        });
        $a = $this->post_('integrations', ['connector_code' => 'woocommerce', 'label' => 'Woo', 'environment' => 'live', 'credentials' => ['url' => 'https://shop.example.com', 'consumer_key' => 'ck_x', 'consumer_secret' => 'cs_x']])->assertCreated()->json();
        $this->assertSame('active', $a['status'], (string) $a['last_error']);
        $this->post_("integrations/{$a['id']}/sync")->assertStatus(202);
        $o = $this->get_('orders')->json('data.0');
        $this->assertSame(['77', 'cod', 100000, 'Maharashtra', 'ready'], [$o['external_order_id'], $o['payment_method'], $o['cod_amount_minor'], $o['shipping_address']['state'], $o['status']]);
    }

    public function test_an_order_that_the_store_ships_itself_shows_here_and_cannot_be_booked(): void
    {
        $this->company();
        $w = $this->warehouse();
        $this->sku('TEE-M', 5, $w['id']);
        $this->addTestCourier();
        $c = $this->post_('custom-connectors', ['name' => 'Own shop', 'kind' => 'channel'])->json();
        $same = fn (string $keys) => array_combine(explode(' ', $keys), explode(' ', $keys));
        $this->post_("custom-connectors/{$c['id']}/versions", ['base_url' => 'https://shop.example.com', 'auth_type' => 'api_key', 'operations' => ['orders' => ['path' => '/feed', 'query' => ['since' => '{{since}}'], 'list' => 'orders']],
            'mapping' => ['order' => $same('external_order_id source_version placed_at total_minor payment_method shipping_address store_shipment cancelled_at') + ['currency' => ['value' => 'INR']], 'item' => $same('external_item_id sku name quantity unit_price_minor')]])->assertCreated();
        $row = ['external_order_id' => '7', 'source_version' => 'a', 'placed_at' => now()->subHour()->toIso8601String(), 'total_minor' => 100000, 'payment_method' => 'cod', 'store_shipment' => ['state' => 'waiting', 'by' => 'Their courier', 'awb' => null],
            'shipping_address' => ['name' => 'Meera Nair', 'phone' => '9876543210', 'line1' => 'Flat 4, Sea View, Carter Road', 'city' => 'Mumbai', 'state' => 'Maharashtra', 'postal_code' => '400050', 'country' => 'IN'], 'items' => [['external_item_id' => '1', 'sku' => 'TEE-M', 'name' => 'Tee', 'quantity' => 2, 'unit_price_minor' => 50000]]];
        Http::fake(['shop.example.com/*' => function () use (&$row) {
            return Http::response(['orders' => [$row]]);
        }]);
        $a = $this->post_('integrations', ['custom_connector_id' => $c['id'], 'label' => 'Own shop', 'environment' => 'live', 'credentials' => ['api_key' => 'k-12345']])->assertCreated()->json();
        $sync = function () use ($a) {
            $this->post_("integrations/{$a['id']}/sync")->assertStatus(202);

            return $this->get_('orders')->json('data.0');
        };
        $o = $sync();
        $this->assertSame(['processing', 'unfulfilled', 'waiting'], [$o['status'], $o['fulfillment_status'], $o['store_shipment']['state']]);
        $this->assertSame(0, (int) $this->inside(fn () => InventoryReservation::count()));
        $this->post_('shipments', ['order_id' => $o['id']])->assertStatus(409)->assertJsonPath('code', 'shipped_by_store');

        $row = ['source_version' => 'b', 'store_shipment' => ['state' => 'delivered', 'by' => 'Their courier', 'awb' => 'X1']] + $row;
        $o = $sync();
        $this->assertSame(['completed', 'fulfilled', 'X1'], [$o['status'], $o['fulfillment_status'], $o['store_shipment']['awb']]);

        // The store hands an order over: from then on it is a normal order here.
        $row = ['source_version' => 'c', 'store_shipment' => null] + $row;
        $o = $sync();
        $this->assertSame(['ready', null], [$o['status'], $o['store_shipment']]);
        $this->post_('shipments', ['order_id' => $o['id'], 'book' => false])->assertSuccessful();
    }

    public function test_an_order_is_taken_from_the_store_only_after_its_yes(): void
    {
        $this->company();
        $w = $this->warehouse();
        $this->sku('TEE-M', 5, $w['id']);
        $this->addTestCourier();
        $say = [409, ['error' => 'It has already been sent to Shipway.']];
        $asked = 0;
        $row = fn ($id) => ['external_order_id' => $id, 'source_version' => 'a', 'placed_at' => now()->subHour()->toIso8601String(), 'total_minor' => 100000, 'payment_method' => 'cod', 'store_shipment' => ['state' => $id === '9' ? 'shipped' : 'waiting', 'by' => 'Shipway', 'awb' => $id === '9' ? 'X9' : null],
            'shipping_address' => ['name' => 'Meera Nair', 'phone' => '9876543210', 'line1' => 'Flat 4, Sea View, Carter Road', 'city' => 'Mumbai', 'state' => 'Maharashtra', 'postal_code' => '400050', 'country' => 'IN'], 'items' => [['external_item_id' => '1', 'sku' => 'TEE-M', 'name' => 'Tee', 'quantity' => 2, 'unit_price_minor' => 50000]]];
        Http::fake(['shop.example.com/*' => function ($r) use (&$say, &$asked, $row) {
            if ($r->method() === 'POST') {
                $asked++;

                return Http::response($say[1], $say[0]);
            }

            return Http::response(['orders' => str_contains($r->url(), 'page=1') ? [$row('8'), $row('9')] : []]);
        }]);
        $a = $this->inside(fn () => OwnStore::connect('Own shop', 'https://shop.example.com/feed.php', str_repeat('k', 40), null));
        $this->post_("integrations/{$a->id}/sync")->assertStatus(202);
        $o = collect($this->get_('orders')->json('data'))->keyBy('external_order_id');
        $book = fn ($id) => $this->post_('shipments', ['order_id' => $o[$id]['id'], 'book' => false]);

        // Only a test courier: the store is not even asked, because then nobody would ship the order.
        $book('8')->assertStatus(409);
        $this->assertSame(0, $asked);
        $this->inside(fn () => IntegrationAccount::where('environment', 'sandbox')->update(['environment' => 'live']));
        $book('9')->assertStatus(409);
        $this->assertSame(0, $asked);
        $r = $book('8')->assertStatus(409)->assertJsonPath('code', 'shipped_by_store')->json();
        $this->assertStringContainsString('already been sent to Shipway', json_encode($r));
        $this->assertSame('waiting', $this->get_("orders/{$o['8']['id']}")->json('store_shipment.state'));
        $say = [200, ['oops' => 1]]; // An answer that is not a clear yes.
        $book('8')->assertStatus(409);
        $say = [200, ['taken' => true]];
        $book('8')->assertSuccessful();
        $this->assertSame(3, $asked);
        // Connecting again keeps the one account and takes the newest steps.
        $this->inside(fn () => DB::table('custom_connector_versions')->update(['definition' => json_encode(['operations' => ['orders' => ['method' => 'GET', 'path' => '/feed.php']]])]));
        $b = $this->inside(fn () => OwnStore::connect('Own shop', 'https://shop.example.com/feed.php', str_repeat('m', 40), null));
        $this->assertSame([$a->id, true], [$b->id, $this->inside(fn () => Registry::channel($b)->canHandOver())]);
        $this->assertNull($this->get_("orders/{$o['8']['id']}")->json('store_shipment'));
    }

    public function test_custom_store_and_custom_courier_from_the_builder(): void
    {
        $this->company();
        $this->warehouse();
        $c = $this->post_('custom-connectors', ['name' => 'My Laravel shop', 'kind' => 'channel'])->assertCreated()->json();
        $def = ['base_url' => 'https://shop.example.com/api', 'auth_type' => 'bearer', 'operations' => ['orders' => ['method' => 'GET', 'path' => '/orders', 'query' => ['since' => '{{since}}'], 'list' => 'data']],
            'mapping' => ['items_path' => 'lines', 'order' => ['external_order_id' => ['path' => 'id', 'transform' => ['string']], 'order_number' => ['path' => 'no', 'transform' => ['string']], 'placed_at' => 'date', 'currency' => ['value' => 'INR'], 'total_minor' => ['path' => 'total', 'transform' => ['minor']], 'payment_method' => ['path' => 'pay', 'transform' => [['map' => ['COD' => 'cod', '*' => 'prepaid']]]],
                'shipping_address.name' => 'ship.name', 'shipping_address.phone' => 'ship.phone', 'shipping_address.line1' => 'ship.address', 'shipping_address.city' => 'ship.city', 'shipping_address.state' => 'ship.state', 'shipping_address.postal_code' => ['path' => 'ship.pin', 'transform' => ['string']], 'shipping_address.country' => ['value' => 'IN']],
                'item' => ['external_item_id' => ['path' => 'id', 'transform' => ['string']], 'sku' => 'sku', 'name' => 'title', 'quantity' => ['path' => 'qty', 'transform' => ['integer']], 'unit_price_minor' => ['path' => 'price', 'transform' => ['minor']]]]];
        $row = ['id' => 9, 'no' => 'L-9', 'date' => now()->subHour()->toIso8601String(), 'total' => '1000.00', 'pay' => 'COD', 'ship' => ['name' => 'Meera Nair', 'phone' => '9876543210', 'address' => 'Flat 4, Sea View, Carter Road', 'city' => 'Mumbai', 'state' => 'Maharashtra', 'pin' => 400050], 'lines' => [['id' => 1, 'sku' => 'TEE-M', 'title' => 'Tee', 'qty' => 2, 'price' => '500.00']]];
        $this->post_("custom-connectors/{$c['id']}/versions", ['base_url' => 'http://10.0.0.1'] + $def)->assertStatus(422);
        $this->post_("custom-connectors/{$c['id']}/versions", $def)->assertCreated();
        $t = $this->post_("custom-connectors/{$c['id']}/test", ['sample' => ['data' => [$row]]])->assertOk()->json();
        $this->assertTrue($t['succeeded'], json_encode($t['checks']));
        Http::fake(['shop.example.com/*' => Http::response(['data' => [$row]])]);
        $a = $this->post_('integrations', ['custom_connector_id' => $c['id'], 'label' => 'Laravel', 'environment' => 'live', 'credentials' => ['token' => 'tok-12345']])->assertCreated()->json();
        $this->assertSame('active', $a['status'], (string) $a['last_error']);
        $this->post_("integrations/{$a['id']}/sync")->assertStatus(202);
        $o = $this->get_('orders')->json('data.0');
        $this->assertSame(['9', 'cod', 100000, 'ready'], [$o['external_order_id'], $o['payment_method'], $o['total_minor'], $o['status']]);

        $k = $this->post_('custom-connectors', ['name' => 'My courier', 'kind' => 'courier'])->json();
        $book = ['base_url' => 'https://courier.example.com', 'auth_type' => 'api_key', 'auth' => ['name' => 'X-Key'], 'operations' => ['check' => ['method' => 'GET', 'path' => '/me'], 'book' => ['method' => 'POST', 'path' => '/book', 'body' => ['ref' => '{{reference}}', 'pin' => '{{to.postal_code}}', 'cod' => '{{cod_minor|rupees}}'], 'success' => ['path' => 'ok', 'equals' => true]]]];
        $this->post_("custom-connectors/{$k['id']}/versions", $book)->assertStatus(422)->assertJsonPath('errors.0.field', 'operations.book.response');
        $book['operations']['book']['response'] = ['awb' => 'awb', 'error' => 'message'];
        $this->post_("custom-connectors/{$k['id']}/versions", $book)->assertCreated();
        Http::fake(['courier.example.com/me' => Http::response(['ok' => true]), 'courier.example.com/book' => Http::sequence()->push(['ok' => false, 'message' => 'No service'])->push(['hello' => 1])->push(['ok' => true, 'awb' => 'CUST12345'])]);
        $ka = $this->post_('integrations', ['custom_connector_id' => $k['id'], 'label' => 'Courier', 'environment' => 'live', 'credentials' => ['api_key' => 'k-123456']])->assertCreated()->json();
        $svc = $this->post_('courier-services', ['integration_account_id' => $ka['id'], 'provider_service_code' => 'STD', 'name' => 'Standard', 'mode' => 'surface', 'supports_cod' => true, 'volumetric_divisor' => 5000])->assertCreated()->json();
        $card = $this->post_('rate-cards', ['name' => '2026', 'courier_service_id' => $svc['id'], 'valid_from' => now()->subDay()->toDateString(), 'gst_bp' => 1800, 'slabs' => array_map(fn ($z) => ['zone' => $z, 'direction' => 'forward', 'base_weight_g' => 500, 'base_price_minor' => 4000, 'step_weight_g' => 500, 'step_price_minor' => 3000], ['A', 'B', 'C', 'D', 'E'])])->assertCreated()->json();
        $this->post_("rate-cards/{$card['id']}/activate")->assertOk();
        $s = $this->post_('shipments', ['order_id' => $o['id']])->assertStatus(202)->json();
        $this->assertSame('booking_failed', $s['status']);
        $s = $this->post_("shipments/{$s['id']}/book")->assertStatus(202)->json();
        $this->assertContains($s['status'], ['booking_failed', 'booking_unknown']);
        if ($s['status'] === 'booking_unknown') {
            $this->post_("shipments/{$s['id']}/resolve", ['action' => 'not_booked', 'note' => 'Checked by phone'])->assertOk();
        }
        $this->post_("shipments/{$s['id']}/book")->assertStatus(202)->assertJsonPath('awb_numbers.0', 'CUST12345');
    }

    public function test_a_graphql_courier_never_counts_an_error_as_booked(): void
    {
        $this->company();
        $this->warehouse();
        $this->sku();
        $k = $this->post_('custom-connectors', ['name' => 'Graph courier', 'kind' => 'courier'])->json();
        $q = 'mutation Book($ref: String!, $pin: String!) { book(ref: $ref, pin: $pin) { awb } }';
        $def = ['base_url' => 'https://graph.example.com', 'auth_type' => 'bearer', 'operations' => ['check' => ['path' => '/graphql', 'graphql' => '{ me { id } }'],
            'book' => ['path' => '/graphql', 'graphql' => str_replace('$ref,', '{{reference}},', $q), 'variables' => ['ref' => '{{reference}}', 'pin' => '{{to.postal_code}}'], 'response' => ['awb' => 'data.book.awb']]]];
        $this->post_("custom-connectors/{$k['id']}/versions", $def)->assertStatus(422)->assertJsonPath('errors.0.field', 'operations.book.graphql');
        $def['operations']['book']['graphql'] = $q;
        $this->post_("custom-connectors/{$k['id']}/versions", $def)->assertCreated();
        $answers = Http::sequence()->push(['data' => ['me' => ['id' => 1]]])->push(['errors' => [['message' => 'Pin is not served']]])->push(['data' => ['book' => ['awb' => 'GQL12345']], 'errors' => [['message' => 'Half done']]])->push(['data' => ['book' => ['awb' => 'GQL12345']]]);
        $sent = [];
        Http::fake(function ($r) use ($answers, &$sent) {
            $sent[] = $r;

            return $answers($r);
        });
        $a = $this->post_('integrations', ['custom_connector_id' => $k['id'], 'label' => 'Graph', 'environment' => 'live', 'credentials' => ['token' => 'tok-12345']])->assertCreated()->json();
        $this->assertSame('active', $a['status'], (string) $a['last_error']);
        $svc = $this->post_('courier-services', ['integration_account_id' => $a['id'], 'provider_service_code' => 'STD', 'name' => 'Standard', 'mode' => 'surface', 'supports_cod' => true, 'volumetric_divisor' => 5000])->assertCreated()->json();
        $card = $this->post_('rate-cards', ['name' => '2026', 'courier_service_id' => $svc['id'], 'valid_from' => now()->subDay()->toDateString(), 'gst_bp' => 1800, 'slabs' => array_map(fn ($z) => ['zone' => $z, 'direction' => 'forward', 'base_weight_g' => 500, 'base_price_minor' => 4000, 'step_weight_g' => 500, 'step_price_minor' => 3000], ['A', 'B', 'C', 'D', 'E'])])->assertCreated()->json();
        $this->post_("rate-cards/{$card['id']}/activate")->assertOk();
        $s = $this->post_('shipments', ['order_id' => $this->order()['id'], 'courier_service_id' => $svc['id']])->assertStatus(202)->json();
        $this->assertSame('booking_failed', $s['status']);
        $this->assertSame('POST', $sent[1]->method());
        $body = json_decode($sent[1]->body(), true);
        $this->assertSame([$q, '400050'], [$body['query'], $body['variables']['pin']]);
        $this->post_("shipments/{$s['id']}/book")->assertStatus(202)->assertJsonPath('status', 'booking_unknown');
        $this->post_("shipments/{$s['id']}/resolve", ['action' => 'not_booked', 'note' => 'Checked by phone'])->assertOk();
        $this->post_("shipments/{$s['id']}/book")->assertStatus(202)->assertJsonPath('awb_numbers.0', 'GQL12345');
    }
}
