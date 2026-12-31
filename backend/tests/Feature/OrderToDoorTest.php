<?php

namespace Tests\Feature;

use App\Models\OrderAddress;
use App\Models\Shipment;
use Tests\TestCase;

/** One order through every screen, with the test courier. */
class OrderToDoorTest extends TestCase
{
    private function ready(): array
    {
        $this->company();
        $w = $this->warehouse();
        $sku = $this->sku('TEE-M', 10, $w['id']);
        $this->addTestCourier();

        return [$w, $sku, $this->order()];
    }

    public function test_order_is_checked_booked_packed_and_delivered(): void
    {
        [$w, $sku, $o] = $this->ready();
        $this->assertSame('ready', $o['status']);
        $this->assertSame($w['id'], $o['warehouse_id']);
        $this->assertSame(100000, $o['cod_amount_minor']);
        $this->assertSame(8, $this->get_('inventory')->json('data.0.available'), 'Two pieces are kept for the order.');

        $c = $this->post_('rates/compare', ['order_id' => $o['id'], 'origin' => ['postal_code' => '110001', 'country' => 'IN'], 'destination' => ['postal_code' => '400050', 'country' => 'IN'], 'payment_method' => 'cod', 'cod_amount_minor' => 100000, 'declared_value_minor' => 100000, 'currency' => 'INR', 'packages' => [['weight_g' => 600, 'length_mm' => 250, 'width_mm' => 200, 'height_mm' => 60]]])->assertOk();
        $this->assertCount(2, $c->json('quotes'));
        $this->assertNotNull($c->json('suggestion.quote_id'));

        $s = $this->booked($o);
        $this->assertSame('booked', $s['status']);
        $this->assertTrue($s['is_test']);
        $this->assertStringStartsWith('TEST', $s['awb_numbers'][0]);
        $this->post_('shipments', ['order_id' => $o['id']])->assertStatus(409);

        $docs = $this->get_("shipments/{$s['id']}/documents")->assertOk()->json('data');
        $this->assertStringStartsWith('%PDF', $this->get($docs[0]['url'])->assertOk()->streamedContent());
        $this->get(preg_replace('/signature=\w{4}/', 'signature=0000', $docs[0]['url']))->assertForbidden();

        $box = $s['packages'][0];
        $scan = fn (string $code, string $stage = 'pack', ?string $p = null) => $this->post_('scans', ['warehouse_id' => $w['id'], 'stage' => $stage, 'barcode' => $code, 'package_id' => $p])->assertOk()->json('result');
        $this->assertSame('match', $scan($box['barcode']));
        $this->assertSame('match', $scan('890TEE-M', 'pack', $box['id']));
        $this->post_("packages/{$box['id']}/packed")->assertStatus(409);
        $this->assertSame('match', $scan('TEE-M', 'pack', $box['id']));
        $this->assertSame('duplicate', $scan('TEE-M', 'pack', $box['id']));
        $this->assertSame('unknown', $scan('NOPE', 'pack', $box['id']));
        $this->post_("packages/{$box['id']}/packed")->assertOk();

        $p = $this->post_('pickups', ['warehouse_id' => $w['id'], 'integration_account_id' => $s['integration_account_id'], 'pickup_date' => now('Asia/Kolkata')->toDateString(), 'shipment_ids' => [$s['id']]])->assertStatus(202);
        $this->assertSame('confirmed', $p->json('status'));
        $m = $this->post_('manifests', ['warehouse_id' => $w['id'], 'integration_account_id' => $s['integration_account_id'], 'shipment_ids' => [$s['id']]])->assertCreated()->json();
        $this->post_('manifests', ['warehouse_id' => $w['id'], 'integration_account_id' => $s['integration_account_id'], 'shipment_ids' => [$s['id']]])->assertStatus(409);
        $m = $this->post_("manifests/{$m['id']}/close")->assertOk()->json();
        $this->assertStringStartsWith('%PDF', $this->get($m['document']['url'])->streamedContent());
        $this->post_("manifests/{$m['id']}/hand-over", ['receiver_name' => 'Driver'])->assertOk();

        foreach (['picked_up', 'in_transit', 'out_for_delivery', 'delivered'] as $x) {
            $this->post_("shipments/{$s['id']}/test-scan", ['status' => $x, 'location' => 'Mumbai'])->assertOk();
            $this->travel(1)->minutes();
        }
        $s = $this->get_("shipments/{$s['id']}")->json();
        $this->assertSame('delivered', $s['status']);
        $this->assertNotNull($s['delivered_at']);
        $this->assertSame('delivered', $this->get_("tracking/{$s['awb_numbers'][0]}")->assertOk()->json('status'));
        $this->assertSame('delivered', $this->getJson('/public/track/'.basename($s['tracking_url']))->assertOk()->json('status'));
        $this->getJson('/public/track/'.strrev(basename($s['tracking_url'])))->assertNotFound();
        $this->assertSame([], $this->get_('ledger-entries')->json('data'), 'A test shipment records no money.');
        $this->post_("shipments/{$s['id']}/cancel")->assertStatus(409);
    }

    public function test_failed_delivery_buyer_request_and_return_to_origin(): void
    {
        [, , $o] = $this->ready();
        $s = $this->booked($o);
        $scan = function (string $x) use ($s) {
            $this->travel(1)->minutes();
            $this->post_("shipments/{$s['id']}/test-scan", ['status' => $x, 'remarks' => 'Customer refused to accept'])->assertOk();
        };
        array_map($scan, ['picked_up', 'out_for_delivery', 'ndr']);
        $case = $this->get_('ndr-cases')->assertOk()->json('data.0');
        $this->assertSame('open', $case['status']);
        $this->assertSame('refused', $case['reason']);
        $token = basename($s['tracking_url']);
        $this->postJson("/public/track/$token/ask", ['action' => 'reschedule', 'reschedule_on' => now()->addDays(3)->toDateString()])->assertCreated();
        $this->postJson("/public/track/$token/ask", ['action' => 'reattempt'])->assertStatus(409);
        $a = $this->get_("ndr-cases/{$case['id']}")->json('actions.0');
        $this->assertSame(['customer', 'queued'], [$a['requested_by'], $a['status']]);
        $this->post_("ndr-cases/{$case['id']}/actions/{$a['id']}/send")->assertStatus(202);
        $this->post_("ndr-cases/{$case['id']}/actions/{$a['id']}/send")->assertStatus(409);
        array_map($scan, ['rto_initiated', 'rto_in_transit', 'rto_delivered']);
        $this->assertSame('converted_to_rto', $this->get_("ndr-cases/{$case['id']}")->json('status'));
        $r = $this->get_('rtos')->assertOk()->json('data.0');
        $this->post_("rtos/{$r['id']}/receive", ['result' => 'restocked'])->assertOk();
        $this->post_("rtos/{$r['id']}/receive", ['result' => 'restocked'])->assertStatus(409);
    }

    public function test_return_inspection_and_refund(): void
    {
        [, , $o] = $this->ready();
        $s = $this->booked($o);
        $item = $o['items'][0]['id'];
        $new = ['order_id' => $o['id'], 'type' => 'return', 'items' => [['order_item_id' => $item, 'quantity' => 1, 'reason_code' => 'size_or_fit']]];
        $this->post_('returns', $new)->assertStatus(409);
        $this->post_("shipments/{$s['id']}/test-scan", ['status' => 'delivered'])->assertOk();
        $r = $this->post_('returns', $new)->assertCreated()->json();
        $r = $this->post_("returns/{$r['id']}/approve")->assertStatus(202)->json();
        $this->assertSame('pickup_booked', $r['status']);
        $this->assertSame('reverse', $r['shipment']['direction']);
        $this->post_("returns/{$r['id']}/receive")->assertOk();
        $ri = $r['items'][0]['id'];
        $this->post_("returns/{$r['id']}/inspections", ['return_item_id' => $ri, 'result' => 'fail', 'disposition' => 'restock', 'quantity' => 1])->assertStatus(422);
        $r = $this->post_("returns/{$r['id']}/inspections", ['return_item_id' => $ri, 'result' => 'pass', 'disposition' => 'restock', 'quantity' => 1])->assertCreated()->json();
        $this->assertSame('inspected', $r['status']);
        $this->assertSame('pending', $r['refund_status']);
        $this->post_('refunds', ['order_id' => $o['id'], 'amount_minor' => 999999, 'currency' => 'INR', 'method' => 'upi'])->assertStatus(422);
        $f = $this->post_('refunds', ['order_id' => $o['id'], 'return_id' => $r['id'], 'amount_minor' => 50000, 'currency' => 'INR', 'method' => 'upi'])->assertCreated()->json();
        $this->post_("refunds/{$f['id']}/close", ['paid' => true, 'reference' => 'UTR1'])->assertOk();
        $this->assertSame('closed', $this->get_("returns/{$r['id']}")->json('status'));
        $this->assertSame(0, array_sum(array_column($this->get_('ledger-entries')->json('data'), 'amount_minor')));
    }

    public function test_courier_refusal_and_silence_are_never_shown_as_booked(): void
    {
        [$w] = $this->ready();
        $this->sku('B', 5, $w['id']);
        // These two pincodes are not real, so the address is fixed by hand first.
        Shipment::unguard();
        foreach (['999002' => 'booking_failed', '999003' => 'booking_unknown'] as $pin => $want) {
            $o = $this->order();
            $this->inside(fn () => OrderAddress::where('order_id', $o['id'])->update(['postal_code' => (string) $pin]));
            $s = $this->booked($o);
            $this->assertSame($want, $s['status']);
            $this->assertSame([], $s['awb_numbers']);
            $this->assertNull($s['provider_confirmed_at']);
            if ($want === 'booking_unknown') {
                $this->post_("shipments/{$s['id']}/book")->assertStatus(409);
                $this->post_("shipments/{$s['id']}/resolve", ['action' => 'not_booked', 'note' => 'Not in the courier panel'])->assertOk();
                $this->assertSame('booking_failed', $this->get_("shipments/{$s['id']}")->json('status'));
            }
        }
    }

    public function test_bulk_booking_and_labels(): void
    {
        [$w] = $this->ready();
        $this->post_('inventory/adjustments', ['sku' => 'TEE-M', 'warehouse_id' => $w['id'], 'quantity' => 50, 'reason' => 'receipt']);
        $good = [$this->order(), $this->order(), $this->order()];
        $bad = $this->order([], ['postal_code' => '']);
        $this->assertSame('new', $bad['status']);
        $j = $this->post_('shipments/bulk-book', ['ids' => array_column([...$good, $bad], 'id')])->assertStatus(202)->json();
        $j = $this->get_("jobs/{$j['id']}")->assertOk()->json();
        $this->assertSame(['partly_failed', 3, 1], [$j['status'], $j['succeeded'], $j['failed']]);
        $ids = array_values(array_filter(array_column($j['results'], 'shipment_id')));
        $l = $this->post_('labels', ['ids' => $ids, 'size' => 'A4'])->assertStatus(202)->json();
        $l = $this->get_("jobs/{$l['id']}")->json();
        $this->assertSame('completed', $l['status']);
        $this->assertStringStartsWith('%PDF', $this->get($l['document']['url'])->assertOk()->streamedContent());
    }

    public function test_assigning_one_courier_to_many_orders_with_their_boxes(): void
    {
        [$w] = $this->ready();
        $this->post_('inventory/adjustments', ['sku' => 'TEE-M', 'warehouse_id' => $w['id'], 'quantity' => 50, 'reason' => 'receipt']);
        $ids = array_column([$this->order(), $this->order()], 'id');
        $this->call_('PATCH', "orders/{$ids[0]}", ['package' => ['weight_g' => 750]])->assertOk()->assertJsonPath('box.weight_g', 750)->assertJsonPath('box.from', 'set');
        $this->post_('orders/bulk', ['ids' => $ids, 'action' => 'package', 'package' => ['length_mm' => 120, 'width_mm' => 110, 'height_mm' => 90]])->assertOk()->assertJsonPath('succeeded', 2);
        $service = collect($this->get_('courier-services')->json('data'))->where('mode', '!=', 'international')->last();
        $j = $this->post_('shipments/bulk-book', ['ids' => $ids, 'courier_service_id' => $service['id']])->assertStatus(202)->json();
        $this->assertSame(['completed', 2], [$this->get_("jobs/{$j['id']}")->json('status'), $this->get_("jobs/{$j['id']}")->json('succeeded')]);
        $s = $this->get_("orders/{$ids[0]}")->json();
        $this->assertSame([750, 120, 110, 90, 'shipment'], [$s['box']['weight_g'], $s['box']['length_mm'], $s['box']['width_mm'], $s['box']['height_mm'], $s['box']['from']]);
        $this->assertSame($service['id'], $s['shipments'][0]['courier_service_id']);
        $this->assertNotEmpty($s['shipment']['awb_numbers']);
        $this->call_('PATCH', "orders/{$ids[0]}", ['package' => ['weight_g' => 900]])->assertStatus(409);
        // Labels and cancelling work with the orders themselves.
        $l = $this->get_('jobs/'.$this->post_('labels', ['ids' => $ids])->json('id'))->json();
        $this->assertNotEmpty($l['document']['url']);
        $this->assertSame(2, $this->get_('jobs/'.$this->post_('shipments/bulk-cancel', ['ids' => $ids])->assertStatus(202)->json('id'))->json('succeeded'));
        $this->assertSame('cancelled', $this->get_("orders/{$ids[1]}")->json('shipments.0.status'));
        $this->assertSame(2, $this->get_('jobs/'.$this->post_('shipments/bulk-cancel', ['ids' => $ids])->json('id'))->json('failed'));
    }

    public function test_hold_release_cancel_give_stock_back(): void
    {
        [, , $o] = $this->ready();
        $this->post_("orders/{$o['id']}/hold", ['reason' => 'Call the buyer'])->assertOk()->assertJsonPath('status', 'on_hold');
        $this->post_('shipments', ['order_id' => $o['id']])->assertStatus(409);
        $this->post_("orders/{$o['id']}/release")->assertOk()->assertJsonPath('status', 'ready');
        $s = $this->booked($o);
        $this->post_("orders/{$o['id']}/cancel")->assertStatus(409);
        $this->post_("shipments/{$s['id']}/cancel")->assertStatus(202);
        $this->assertSame('cancelled', $this->get_("shipments/{$s['id']}")->json('status'));
        $this->post_("orders/{$o['id']}/cancel", ['reason' => 'Buyer asked'])->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame(10, $this->get_('inventory')->json('data.0.available'));
    }

    public function test_address_fix_makes_the_order_ready(): void
    {
        $this->ready();
        $o = $this->order([], ['phone' => '123', 'postal_code' => '40005']);
        $this->assertSame('new', $o['status']);
        $this->assertNotEmpty($o['address_issues']);
        $o = $this->call_('PATCH', "orders/{$o['id']}", ['shipping_address' => ['phone' => '9876501234', 'postal_code' => '400050']])->assertOk()->json();
        $this->assertSame('ready', $o['status']);
    }

    public function test_the_same_order_twice_is_stored_once(): void
    {
        $this->ready();
        $d = self::orderData();
        $a = $this->post_('orders', $d)->assertCreated()->json('id');
        $b = $this->post_('orders', $d)->assertOk()->json('id');
        $this->assertSame($a, $b);
    }
}
