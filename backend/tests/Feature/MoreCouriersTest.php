<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Ekart, the two aggregators and the three international couriers, with answers in the shape of their documents. No real call is made. */
class MoreCouriersTest extends TestCase
{
    /** @var list<Request> */
    private array $sent = [];

    /** @var array<string, mixed> */
    private array $say = [];

    private const PDF = "%PDF-1.4\nlabel\n%%EOF";

    private const ABROAD = ['name' => 'Sam Lee', 'phone' => '+14155550123', 'line1' => '500 Market Street', 'line2' => null, 'city' => 'San Francisco', 'state' => 'CA', 'postal_code' => '94105', 'country' => 'US'];

    private function connect(string $code, array $credentials, array $answers, bool $abroad = false): array
    {
        Http::fake(function (Request $r) use ($answers) {
            $this->sent[] = $r;
            $path = $r->method().' '.parse_url($r->url(), PHP_URL_PATH);
            foreach ($this->say + $answers as $part => $a) {
                if (str_contains($path, $part)) {
                    $a = $a instanceof \Closure ? $a($r) : $a;

                    return is_array($a) ? Http::response($a) : $a;
                }
            }

            return Http::response(['message' => 'no answer for '.$path], 404);
        });
        $this->company();
        $w = $this->warehouse();
        $settings = ['brand' => ['support_email' => 'help@example.com']];
        if ($abroad) {
            $settings['export'] = ['iec' => 'AAAAA0000A', 'terms' => 'DAP', 'lut' => 'AD070326000001A'];
            $this->post_('products', ['name' => 'Cotton tee', 'hsn_code' => '61091000', 'tax_rate_bp' => 500, 'origin_country' => 'IN', 'customs_description' => 'Cotton knitted T-shirt', 'skus' => [['code' => 'TEE-M', 'weight_g' => 300, 'length_mm' => 250, 'width_mm' => 200, 'height_mm' => 30]]])->assertCreated();
        } else {
            $this->sku('TEE-M', 20, $w['id']);
        }
        $this->call_('PUT', 'settings', ['name' => 'Asha Store', 'gstin' => '07AAAAA0000A1Z5', 'settings' => $settings])->assertOk();
        $a = $this->post_('integrations', ['connector_code' => $code, 'label' => $code, 'environment' => 'live', 'credentials' => $credentials])->assertCreated()->json();
        $this->assertSame('active', $a['status'], json_encode($a));

        return $a + ['warehouse' => $w['id']];
    }

    /** @return list<Request> */
    private function calls(string $part): array
    {
        return array_values(array_filter($this->sent, fn ($r) => str_contains($r->method().' '.$r->url(), $part)));
    }

    private function refresh(array $s): array
    {
        $this->travel(15)->minutes();

        return $this->post_("shipments/{$s['id']}/refresh-tracking")->assertStatus(202)->json();
    }

    private function good(array $s, string $awb): void
    {
        $this->assertSame(['booked', $awb], [$s['status'], $s['awb_numbers'][0] ?? null], json_encode($s['booking_error']));
    }

    private function send_abroad(): array
    {
        return $this->booked($this->order(['payment_method' => 'prepaid', 'cod_amount_minor' => 0], self::ABROAD));
    }

    private function pickup(array $a, array $s)
    {
        return $this->post_('pickups', ['warehouse_id' => $a['warehouse'], 'integration_account_id' => $a['id'], 'pickup_date' => now('Asia/Kolkata')->addDay()->toDateString(), 'shipment_ids' => [$s['id']]])->assertStatus(202)->json();
    }

    public function test_ekart_sends_the_service_and_turns_the_addresses_of_a_return(): void
    {
        $this->connect('ekart', ['client_id' => 'cid', 'username' => 'u', 'password' => 'secret-pw'], [
            'auth/token/cid' => ['access_token' => 'ek-token', 'expires_in' => 3600],
            'GET /api/v2/addresses' => [], 'POST /api/v2/address' => ['status' => true, 'alias' => 'EK-HOME'],
            'GET /api/v2/serviceability' => ['status' => true, 'details' => ['cod' => true, 'forward_drop' => true, 'reverse_pickup' => true]],
            'data/v3/serviceability' => fn ($r) => [['tat' => ['max' => 4], 'forwardDeliveredCharges' => ['forwardFreight' => $r['serviceType'] === 'SURFACE' ? '50' : '90', 'forwardFuelSurcharge' => '5', 'codCharges' => '30', 'deliveredTotalTax' => '15.3', 'totalForwardDeliveredEstimate' => $r['serviceType'] === 'SURFACE' ? '100.3' : '140.3'],
                'reverseDeliveredCharges' => ['reverseFreight' => '70', 'reverseFuelSurcharge' => '7', 'reverseTotalTax' => '13.86', 'totalReverseDeliveredCharges' => '90.86']]],
            'package/create' => fn ($r) => ['status' => true, 'remark' => 'Successfully created shipment', 'tracking_id' => $r['payment_mode'] === 'Pickup' ? 'EKR1' : 'EK1', 'vendor' => 'EKART'],
        ]);
        $o = $this->order();
        $s = $this->booked($o);
        $this->good($s, 'EK1');
        $b = $this->calls('package/create')[0];
        $this->assertSame(['SURFACE', 'COD', 1000, 400050, 'EK-HOME'], [$b['service'], $b['payment_mode'], (int) $b['cod_amount'], $b['drop_location']['pin'], $b['pickup_location']['name']]);

        $ms = fn ($m) => now()->addMinutes($m)->getTimestampMs();
        $this->say['api/v1/track/EK1'] = ['track' => ['status' => 'Delivered', 'ctime' => $ms(3), 'details' => [['status' => 'Picked Up', 'ctime' => $ms(1)], ['status' => 'Out for Delivery', 'ctime' => $ms(2)]]]];
        $this->assertSame('delivered', $this->refresh($s)['status']);
        $r = $this->post_('returns', ['order_id' => $o['id'], 'type' => 'return', 'items' => [['order_item_id' => $o['items'][0]['id'], 'quantity' => 1, 'reason_code' => 'size_or_fit']]])->assertCreated()->json();
        $this->assertSame('pickup_booked', $this->post_("returns/{$r['id']}/approve")->assertStatus(202)->json('status'));
        $b = $this->calls('package/create')[1];
        $this->assertSame(['Pickup', 400050, 110001], [$b['payment_mode'], $b['drop_location']['pin'], $b['pickup_location']['pin']]);
        $this->assertNotSame('', $b['return_reason']);
    }

    public function test_shiprocket_couriers_become_services_and_an_order_without_awb_is_taken_back(): void
    {
        $a = $this->connect('shiprocket', ['email' => 'api@example.com', 'password' => 'secret-pw'], [
            'auth/login' => ['token' => 'sr-token'], 'wallet-balance' => ['data' => ['balance_amount' => '1500.50']],
            'courierListWithCounts' => ['courier_data' => [['id' => 10, 'name' => 'DTDC Surface'], ['id' => 24, 'name' => 'Xpressbees Air']]],
            'courier/serviceability' => ['data' => ['available_courier_companies' => [['courier_company_id' => 10, 'rate' => 82.5, 'cod_charges' => 32.5, 'estimated_delivery_days' => '4', 'charge_weight' => 1]]]],
            'GET /v1/external/settings/company/pickup' => ['data' => ['shipping_address' => []]], 'addpickup' => ['success' => true],
            'orders/create/adhoc' => ['order_id' => 777, 'shipment_id' => 888, 'status' => 'NEW'], 'POST /v1/external/orders/cancel' => ['message' => 'done'],
            'assign/awb' => ['awb_assign_status' => 1, 'response' => ['data' => ['awb_code' => 'SRAWB1', 'courier_company_id' => 10, 'applied_weight' => 0.7]]],
            'generate/pickup' => ['pickup_status' => 1, 'response' => ['pickup_token_number' => 'TOK-9']],
        ]);
        $this->assertSame(['DTDC Surface', 'Xpressbees Air'], collect($this->get_('courier-services')->json('data'))->where('integration_account_id', $a['id'])->pluck('name')->sort()->values()->all());

        $this->say['assign/awb'] = ['awb_assign_status' => 0, 'response' => ['data' => ['awb_assign_error' => 'Wallet balance is low']]];
        $s = $this->booked($this->order());
        $this->assertSame(['booking_failed', []], [$s['status'], $s['awb_numbers']]);
        $this->assertStringContainsString('Wallet balance', $s['booking_error']['message']);
        $this->assertSame([777], $this->calls('orders/cancel')[0]['ids']);

        unset($this->say['assign/awb']);
        $this->post_("shipments/{$s['id']}/book")->assertStatus(202);
        $s = $this->get_("shipments/{$s['id']}")->json();
        $this->good($s, 'SRAWB1');
        $this->assertSame([888, 10], [$this->calls('assign/awb')[1]['shipment_id'], $this->calls('assign/awb')[1]['courier_id']]);
        $this->assertSame('confirmed', $this->pickup($a, $s)['status']);

        $at = fn ($m) => now('Asia/Kolkata')->addMinutes($m)->format('Y-m-d H:i:s');
        $this->say['track/awbs'] = ['SRAWB1' => ['tracking_data' => ['shipment_status' => 21, 'shipment_track_activities' => [['date' => $at(1), 'activity' => 'Picked', 'sr-status' => 42], ['date' => $at(2), 'activity' => 'Not home', 'sr-status' => 21]]]]];
        $this->assertSame('ndr', $this->refresh($s)['status']);
        $this->say['ndr/SRAWB1/action'] = [];
        $this->post_('ndr-cases/'.$this->get_('ndr-cases')->json('data.0.id').'/actions', ['action' => 'reattempt'])->assertStatus(202);
        $this->assertSame('re-attempt', $this->calls('/ndr/')[0]['action']);
        $this->assertStringNotContainsString('sr-token', $this->get_("integrations/{$a['id']}/requests")->getContent());
    }

    public function test_shipway_books_with_the_chosen_courier_and_says_when_a_price_is_missing(): void
    {
        $a = $this->connect('shipway', ['email' => 'me@example.com', 'licence_key' => 'secret-key'], [
            'getcarrier' => ['success' => 1, 'message' => [['id' => 5, 'name' => 'Bluedart', 'carrier_title' => 'Blue Dart Air']]],
            'getshipwaycarrierrates' => ['success' => 'success', 'rate_card' => [['carrier_id' => 5, 'delivery_charge' => 75, 'zone' => 'C', 'charged_weight' => 0.7]]],
            'pincodeserviceable' => ['success' => 1, 'message' => [['carrier_id' => 5]]], 'getwarehouses' => ['success' => 1, 'message' => []], 'POST /api/warehouse/' => ['success' => true, 'warehouse_response' => ['warehouse_id' => 9012]],
            'v2orders' => ['success' => true, 'awb_response' => ['success' => true, 'AWB' => 'SW1', 'shipping_url' => 'https://example.com/label.pdf']], 'label.pdf' => fn () => Http::response(self::PDF, 200, ['Content-Type' => 'application/pdf']),
            'POST /api/Cancel/' => ['success' => true, 'shipment_success_tracking_numbers' => 'SW1'],
        ]);
        $this->assertSame(['Blue Dart Air'], collect($this->get_('courier-services')->json('data'))->where('integration_account_id', $a['id'])->pluck('name')->all());
        $s = $this->booked($this->order());
        $this->good($s, 'SW1');
        $b = $this->calls('v2orders')[0];
        $this->assertSame([5, '9012', 'C'], [$b['carrier_id'], (string) $b['warehouse_id'], $b['payment_type']]);
        $this->say['GET /api/tracking'] = [['awb' => 'SW1', 'tracking_details' => ['shipment_status' => 'INT', 'tracking_history' => [['status' => 'Reached hub', 'timestamp' => now('Asia/Kolkata')->addMinutes(2)->format('Y-m-d H:i:s'), 'location' => 'Mumbai']]]]];
        $this->assertSame('in_transit', $this->refresh($s)['status']);

        $this->say['getshipwaycarrierrates'] = ['success' => 'success', 'rate_card' => []];
        $q = $this->post_('rates/compare', ['origin' => ['postal_code' => '110001', 'country' => 'IN'], 'destination' => ['postal_code' => '560001', 'country' => 'IN'], 'payment_method' => 'prepaid', 'declared_value_minor' => 100000, 'currency' => 'INR', 'packages' => [['weight_g' => 700, 'length_mm' => 200, 'width_mm' => 150, 'height_mm' => 50]]])->assertOk()->json('quotes.0');
        $this->assertSame('error', $q['status']);

        $this->say['v2orders'] = ['success' => true, 'awb_response' => ['success' => false, 'message' => 'Pincode closed']];
        $this->say['getshipwaycarrierrates'] = ['success' => 'success', 'rate_card' => [['carrier_id' => 5, 'delivery_charge' => 75]]];
        $this->assertSame('booking_failed', $this->booked($this->order())['status']);
        $this->assertCount(1, $this->calls('Cancelorders'));
    }

    public function test_fedex_books_abroad_with_customs_goods_and_reads_its_label_and_scans(): void
    {
        $a = $this->connect('fedex', ['client_id' => 'cid', 'client_secret' => 'secret-pw', 'account_number' => '740561073'], [
            'oauth/token' => ['access_token' => 'fx-token', 'expires_in' => 3600], 'track/v1/trackingnumbers' => ['output' => ['completeTrackResults' => []]],
            'rates/quotes' => ['output' => ['rateReplyDetails' => [['serviceType' => 'FEDEX_INTERNATIONAL_PRIORITY', 'commit' => ['daysInTransit' => 'THREE_DAYS'], 'ratedShipmentDetails' => [['rateType' => 'ACCOUNT', 'totalNetCharge' => 2360, 'totalNetFedExCharge' => 2000, 'currency' => 'INR']]],
                ['serviceType' => 'INTERNATIONAL_ECONOMY', 'ratedShipmentDetails' => [['rateType' => 'ACCOUNT', 'totalNetCharge' => 20, 'currency' => 'USD']]]]]],
            'ship/v1/shipments/cancel' => ['output' => ['cancelledShipment' => true]],
            'ship/v1/shipments' => ['output' => ['transactionShipments' => [['masterTrackingNumber' => '794953535000', 'pieceResponses' => [['trackingNumber' => '794953535000', 'packageDocuments' => [['contentType' => 'LABEL', 'encodedLabel' => base64_encode(self::PDF)]]]]]]]],
            'pickup/v1/pickups' => ['output' => ['pickupConfirmationCode' => 'FX77']],
        ], true);
        $s = $this->send_abroad();
        $this->good($s, '794953535000');
        $b = $this->calls('ship/v1/shipments')[0]['requestedShipment'];
        $this->assertSame(['FEDEX_INTERNATIONAL_PRIORITY', 'DL', 'CA', 'US'], [$b['serviceType'], $b['shipper']['address']['stateOrProvinceCode'], $b['recipients'][0]['address']['stateOrProvinceCode'], $b['recipients'][0]['address']['countryCode']]);
        $c = $b['customsClearanceDetail'];
        $this->assertSame(['RECIPIENT', '61091000', 'SOLD'], [$c['dutiesPayment']['paymentType'], $c['commodities'][0]['harmonizedCode'], $c['commercialInvoice']['shipmentPurpose']]);
        $this->assertSame('confirmed', $this->pickup($a, $s)['status']);
        $this->say['track/v1/trackingnumbers'] = ['output' => ['completeTrackResults' => [['trackingNumber' => '794953535000', 'trackResults' => [['scanEvents' => [['date' => now()->addMinutes(1)->toIso8601String(), 'eventType' => 'PU', 'eventDescription' => 'Picked up'],
            ['date' => now()->addMinutes(2)->toIso8601String(), 'eventType' => 'DP', 'eventDescription' => 'Left FedEx origin facility', 'scanLocation' => ['city' => 'NEW DELHI', 'countryCode' => 'IN']]]]]]]]];
        $this->assertSame('in_transit', $this->refresh($s)['status']);

        // Without a tracking number in the answer nothing is called booked.
        $this->say['ship/v1/shipments'] = ['output' => ['alerts' => []]];
        $x = $this->send_abroad();
        $this->assertSame(['booking_unknown', []], [$x['status'], $x['awb_numbers']]);
    }

    public function test_dhl_books_abroad_and_is_honest_about_cancelling(): void
    {
        $this->connect('dhl', ['username' => 'key', 'password' => 'secret-pw', 'account_number' => '530000000'], [
            'mydhlapi/rates' => ['products' => [['productCode' => 'P', 'totalPrice' => [['currencyType' => 'BILLC', 'priceCurrency' => 'INR', 'price' => 2950]], 'totalPriceBreakdown' => [['currencyType' => 'BILLC', 'priceBreakdown' => [['typeCode' => 'STTXA', 'price' => 450]]]],
                'deliveryCapabilities' => ['estimatedDeliveryDateAndTime' => now()->addDays(3)->format('Y-m-d').'T23:59:00']]]],
            '/tracking' => fn () => ['shipments' => [['events' => [['date' => now('Asia/Kolkata')->subMinutes(5)->format('Y-m-d'), 'time' => now('Asia/Kolkata')->subMinutes(5)->format('H:i:s'), 'GMTOffset' => '+05:30', 'typeCode' => 'PU', 'description' => 'Shipment picked up']]]]],
            'mydhlapi/shipments' => fn () => Http::response(['shipmentTrackingNumber' => '1234567890', 'documents' => [['imageFormat' => 'PDF', 'typeCode' => 'label', 'content' => base64_encode(self::PDF)]]], 201),
        ], true);
        $s = $this->send_abroad();
        $this->good($s, '1234567890');
        $b = $this->calls('POST https://express.api.dhl.com/mydhlapi/shipments')[0];
        $x = $b['content']['exportDeclarations'][0];
        $this->assertSame(['DAP', 'commercial_purpose_or_sale', 'IN', '61091000'], [$x['incoterm'], $x['exportReasonType'], $x['lineItems'][0]['manufacturerCountry'], $x['lineItems'][0]['commodityCodes'][0]['value']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d GMT\+05:30$/', $b['plannedShippingDateAndTime']);
        $this->post_("shipments/{$s['id']}/cancel");
        $this->assertSame('booked', $this->get_("shipments/{$s['id']}")->json('status'), 'DHL cannot cancel, so nothing is called cancelled.');
        $this->assertSame('picked_up', $this->refresh($s)['status']);
    }

    public function test_aramex_books_abroad_by_a_rate_card_and_reads_errors_inside_a_good_answer(): void
    {
        $a = $this->connect('aramex', ['username' => 'u@example.com', 'password' => 'secret-pw', 'account_number' => '60000', 'account_pin' => '4321', 'account_entity' => 'bom'], [
            'TrackShipments' => ['HasErrors' => false, 'TrackingResults' => []],
            'CreateShipments' => ['HasErrors' => false, 'Notifications' => [], 'Shipments' => [['ID' => '3123456789', 'HasErrors' => false, 'Notifications' => [], 'ShipmentLabel' => ['LabelURL' => 'https://example.com/label.pdf']]]], 'label.pdf' => fn () => Http::response(self::PDF, 200, ['Content-Type' => 'application/pdf']),
        ], true);
        $service = collect($this->get_('courier-services')->json('data'))->where('integration_account_id', $a['id'])->first();
        $card = $this->post_('rate-cards', ['name' => 'Contract', 'courier_service_id' => $service['id'], 'valid_from' => now()->subDay()->toDateString(), 'gst_bp' => 1800, 'slabs' => [['zone' => 'INT', 'direction' => 'forward', 'base_weight_g' => 500, 'base_price_minor' => 150000, 'step_weight_g' => 500, 'step_price_minor' => 60000]]])->assertCreated()->json();
        $this->post_("rate-cards/{$card['id']}/activate")->assertOk();
        $this->say['CreateShipments'] = ['HasErrors' => true, 'Notifications' => [], 'Shipments' => [['ID' => null, 'HasErrors' => true, 'Notifications' => [['Code' => 'ERR06', 'Message' => 'City name is invalid']]]]];
        $o = $this->order(['payment_method' => 'prepaid', 'cod_amount_minor' => 0], self::ABROAD);
        $s = $this->booked($o, ['courier_service_id' => $service['id']]);
        $this->assertSame('booking_failed', $s['status']);
        $this->assertStringContainsString('ERR06 City name is invalid', $s['booking_error']['message']);
        unset($this->say['CreateShipments']);
        $this->post_("shipments/{$s['id']}/book")->assertStatus(202);
        $this->good($this->get_("shipments/{$s['id']}")->json(), '3123456789');
        $b = $this->calls('CreateShipments')[1];
        $this->assertSame(['BOM', 'EXP', 'PPX'], [$b['ClientInfo']['AccountEntity'], $b['Shipments'][0]['Details']['ProductGroup'], $b['Shipments'][0]['Details']['ProductType']]);
        $this->say['TrackShipments'] = ['HasErrors' => false, 'TrackingResults' => [['Key' => '3123456789', 'Value' => [['UpdateCode' => 'X1', 'UpdateDescription' => 'Picked up from shipper', 'UpdateDateTime' => '/Date('.now()->addMinutes(1)->getTimestampMs().'+0530)/', 'UpdateLocation' => 'New Delhi']]]]];
        $this->assertSame('picked_up', $this->refresh($s)['status']);
        $log = $this->get_("integrations/{$a['id']}/requests")->getContent();
        $this->assertStringNotContainsString('secret-pw', $log);
        $this->assertStringNotContainsString('4321', $log);
    }
}
