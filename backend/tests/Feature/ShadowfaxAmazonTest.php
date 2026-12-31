<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Live accounts of both couriers, with answers in the shape of their documents. No real call is made. */
class ShadowfaxAmazonTest extends TestCase
{
    /** @var list<Request> */
    private array $sent = [];

    /** @var array<string, mixed> Answers that a test changes, by part of the path. */
    private array $say = [];

    private function fake(array $answers): void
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
    }

    private function calls(string $part): array
    {
        return array_values(array_filter($this->sent, fn ($r) => str_contains($r->method().' '.$r->url(), $part)));
    }

    private function connect(string $code, array $credentials): array
    {
        $this->company();
        $w = $this->warehouse();
        $this->sku('TEE-M', 20, $w['id']);
        $a = $this->post_('integrations', ['connector_code' => $code, 'label' => $code, 'environment' => 'live', 'credentials' => $credentials])->assertCreated()->json();
        $this->assertSame('active', $a['status'], json_encode($a));

        return $a;
    }

    private function shadowfax(): array
    {
        $this->fake([
            'serviceability' => function (Request $r) {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

                return [['code' => (int) $q['pincodes'], 'services' => ['Regular', 'Surface']]];
            },
            'rate_calculator' => ['shipping_rate' => 60, 'gst' => 10.8, 'zone' => 'C'],
            'POST /api/v3/clients/orders/cancel' => ['responseCode' => 200, 'responseMsg' => 'Request has been marked as cancelled'],
            'POST /api/v3/clients/orders/' => ['message' => 'Success', 'data' => ['id' => 55, 'awb_number' => 'SF1234567FPL']],
            'order_update' => ['message' => 'Request accepted'],
        ]);

        return $this->connect('shadowfax', ['token' => 'sfx-token', 'pickup_type' => 'warehouse']);
    }

    private function amazon(): array
    {
        $rate = ['rateId' => 'rate-1', 'carrierId' => 'ATS', 'serviceId' => 'SWA-IN-OA', 'serviceName' => 'Amazon Shipping Standard', 'totalCharge' => ['value' => 82.6, 'unit' => 'INR'], 'requiresAdditionalInputs' => false,
            'supportedDocumentSpecifications' => [['format' => 'PDF', 'size' => ['width' => 4, 'length' => 6, 'unit' => 'INCH'], 'printOptions' => [['supportedDPIs' => [300], 'supportedPageLayouts' => ['DEFAULT']]]]],
            'availableValueAddedServiceGroups' => [['groupId' => 'g', 'valueAddedServices' => [['id' => 'CollectOnDelivery', 'name' => 'Collect on delivery']]]]];
        $this->fake([
            'auth/o2/token' => ['access_token' => 'lwa-access', 'expires_in' => 3600],
            'accessPoints' => ['payload' => []],
            'shipments/rates' => ['payload' => ['requestToken' => 'req-1', 'rates' => [$rate]]],
            '/cancel' => ['payload' => []],
            'POST /shipping/v2/shipments' => ['payload' => ['shipmentId' => 'amz-ship-1', 'packageDocumentDetails' => [['trackingId' => '363636363636', 'packageDocuments' => []]]]],
            'ndrFeedback' => Http::response('', 204),
        ]);

        return $this->connect('amazon_shipping', ['client_id' => 'cid', 'client_secret' => 'csecret', 'refresh_token' => 'rtoken']);
    }

    private function refresh(array $s): array
    {
        $this->travel(15)->minutes();

        return $this->post_("shipments/{$s['id']}/refresh-tracking")->assertStatus(202)->json();
    }

    public function test_shadowfax_books_tracks_an_ndr_and_asks_for_a_new_attempt(): void
    {
        $this->shadowfax();
        $s = $this->booked($this->order());
        $this->assertSame(['booked', 'SF1234567FPL', false], [$s['status'], $s['awb_numbers'][0], $s['is_test']]);
        $sent = $this->calls('v3/clients/orders/')[0];
        $this->assertSame('Token sfx-token', $sent->header('Authorization')[0]);
        $this->assertSame($s['attempts'][0]['idempotency_key'], $sent['order_details']['client_order_id']);
        $this->assertSame('cod', $sent['order_details']['payment_mode']);
        $this->assertEquals(1000, $sent['order_details']['cod_amount']);

        $at = fn ($m) => now('Asia/Kolkata')->addMinutes($m)->format('Y-m-d\TH:i:s');
        $this->say['bulk_track'] = ['data' => [['awb_number' => 'SF1234567FPL', 'tracking_details' => [
            ['status_id' => 'picked', 'status' => 'Picked', 'created' => $at(1)], ['status_id' => 'ofd', 'status' => 'Out for delivery', 'created' => $at(2)], ['status_id' => 'nc', 'status' => 'Customer not contactable', 'created' => $at(3)]]]]];
        $this->assertSame('ndr', $this->refresh($s)['status']);
        $c = $this->get_('ndr-cases')->json('data.0');
        $this->post_("ndr-cases/{$c['id']}/actions", ['action' => 'reattempt'])->assertStatus(202)->assertJsonPath('status', 'accepted');
        $this->assertSame('reopen_ndr', $this->calls('order_update')[0]['status_update']['status']);
    }

    public function test_shadowfax_refusal_and_cancel_are_reported_as_they_are(): void
    {
        $this->shadowfax();
        $this->say['POST /api/v3/clients/orders/cancel'] = ['responseCode' => 400, 'responseMsg' => 'Order is already picked'];
        $this->say['POST /api/v3/clients/orders/'] = ['message' => 'Failure', 'errors' => 'Pincode is not serviceable'];
        $s = $this->booked($this->order());
        $this->assertSame(['booking_failed', []], [$s['status'], $s['awb_numbers']]);
        $this->assertStringContainsString('not serviceable', $s['booking_error']['message']);

        unset($this->say['POST /api/v3/clients/orders/']);
        $this->post_("shipments/{$s['id']}/book")->assertStatus(202)->assertJsonPath('status', 'booked');
        $this->post_("shipments/{$s['id']}/cancel");
        $this->assertNotSame('cancelled', $this->get_("shipments/{$s['id']}")->json('status'), 'The courier said no, so it is not cancelled.');
        unset($this->say['POST /api/v3/clients/orders/cancel']);
        $this->post_("shipments/{$s['id']}/cancel");
        $this->assertSame('cancelled', $this->get_("shipments/{$s['id']}")->json('status'));
    }

    public function test_shadowfax_is_not_asked_again_after_its_five_minute_window(): void
    {
        $this->shadowfax();
        $this->say['POST /api/v3/clients/orders/'] = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
        $s = $this->booked($this->order());
        $this->assertSame(['booking_unknown', []], [$s['status'], $s['awb_numbers']]);
        $n = count($this->calls('v3/clients/orders/'));
        unset($this->say['POST /api/v3/clients/orders/']);
        $this->travel(10)->minutes();
        $this->post_("shipments/{$s['id']}/resolve", ['action' => 'ask'])->assertStatus(409);
        $this->assertCount($n, $this->calls('v3/clients/orders/'));
    }

    public function test_amazon_logs_in_takes_a_price_and_books_once_with_a_key(): void
    {
        $a = $this->amazon();
        $s = $this->booked($this->order());
        $this->assertSame(['booked', '363636363636'], [$s['status'], $s['awb_numbers'][0]], json_encode($s['booking_error']));
        $buy = collect($this->sent)->first(fn ($r) => str_ends_with($r->url(), '/shipping/v2/shipments'));
        $this->assertSame($s['attempts'][0]['idempotency_key'], $buy->header('x-amzn-IdempotencyKey')[0]);
        $this->assertSame('lwa-access', $buy->header('x-amz-access-token')[0]);
        $this->assertSame(['req-1', 'rate-1', 'CollectOnDelivery'], [$buy['requestToken'], $buy['rateId'], $buy['requestedValueAddedServices'][0]['id']]);
        $this->assertCount(1, $this->calls('auth/o2/token'), 'One login is used for all calls.');
        $log = $this->get_("integrations/{$a['id']}/requests")->getContent();
        foreach (['csecret', 'rtoken', 'lwa-access'] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }

        $at = fn ($m) => now()->addMinutes($m)->toIso8601ZuluString();
        $this->say['GET /shipping/v2/tracking'] = ['payload' => ['eventHistory' => [['eventCode' => 'PickupDone', 'eventTime' => $at(1)], ['eventCode' => 'OutForDelivery', 'eventTime' => $at(2)], ['eventCode' => 'DeliveryAttempted', 'eventTime' => $at(3)]]]];
        $this->assertSame('ndr', $this->refresh($s)['status']);
        $c = $this->get_('ndr-cases')->json('data.0');
        $this->post_("ndr-cases/{$c['id']}/actions", ['action' => 'reattempt'])->assertStatus(202)->assertJsonPath('status', 'accepted');
        // Back at our door after a refusal is a return, not a delivery.
        $this->say['GET /shipping/v2/tracking']['payload']['eventHistory'] = [...$this->say['GET /shipping/v2/tracking']['payload']['eventHistory'], ['eventCode' => 'ReturnInitiated', 'eventTime' => $at(4)], ['eventCode' => 'Delivered', 'eventTime' => $at(5)]];
        $this->assertSame('rto_delivered', $this->refresh($s)['status']);
    }

    public function test_amazon_timeout_repeats_the_same_request_with_the_same_key(): void
    {
        $this->amazon();
        $ok = ['payload' => ['shipmentId' => 'amz-ship-1', 'packageDocumentDetails' => [['trackingId' => '363636363636', 'packageDocuments' => []]]]];
        $down = true;
        $rates = fn () => ['payload' => ['requestToken' => 'req-1', 'rates' => [['rateId' => 'rate-1', 'serviceName' => 'Standard', 'totalCharge' => ['value' => 82.6, 'unit' => 'INR']]]]];
        $this->say = ['shipments/rates' => $rates, 'POST /shipping/v2/shipments' => function () use (&$down, $ok) {
            return $down ? throw new ConnectionException('cURL error 28: Operation timed out') : $ok;
        }];
        $s = $this->booked($this->order());
        $this->assertSame('booking_unknown', $s['status']);
        $down = false;
        $this->post_("shipments/{$s['id']}/resolve", ['action' => 'ask'])->assertOk()->assertJsonPath('status', 'booked');
        $buys = collect($this->sent)->filter(fn ($r) => str_ends_with($r->url(), '/shipping/v2/shipments'))->values();
        $this->assertGreaterThanOrEqual(2, $buys->count());
        $this->assertCount(1, $buys->map(fn ($r) => $r->header('x-amzn-IdempotencyKey')[0].$r->body())->unique());
    }

    public function test_amazon_without_coverage_books_nothing(): void
    {
        $this->amazon();
        $this->say['shipments/rates'] = ['payload' => ['requestToken' => 'x', 'rates' => [], 'ineligibleRates' => [['ineligibilityReasons' => [['code' => 'NO_COVERAGE', 'message' => 'No coverage']]]]]];
        $o = $this->order();
        $r = $this->post_('shipments', ['order_id' => $o['id']]);
        $this->assertNotSame('booked', $r->json('status'));
        $this->assertCount(0, collect($this->sent)->filter(fn ($r) => str_ends_with($r->url(), '/shipping/v2/shipments')));
    }
}
