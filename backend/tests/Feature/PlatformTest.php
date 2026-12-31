<?php

namespace Tests\Feature;

use App\Modules\Events\DeliverWebhook;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Rules, webhooks to customers, files, reports and settings. */
class PlatformTest extends TestCase
{
    public function test_allocation_rules_choose_and_a_person_must_explain(): void
    {
        $this->company();
        $this->warehouse();
        $this->addTestCourier();
        $svc = collect($this->get_('courier-services')->json('data'))->keyBy('name');
        $this->post_('allocation-rules', ['name' => 'COD by air', 'priority' => 1, 'conditions' => ['field' => 'order.payment_method', 'op' => 'eq', 'value' => 'cod'], 'strategy' => 'fixed', 'courier_service_ids' => [$svc['Test Air']['id']]])->assertCreated();
        $this->post_('allocation-rules', ['name' => 'Cheap', 'priority' => 2, 'conditions' => [], 'strategy' => 'cheapest'])->assertCreated();
        $this->post_('allocation-rules', ['name' => 'Same', 'priority' => 2, 'conditions' => [], 'strategy' => 'cheapest'])->assertStatus(422);
        $this->assertSame('Test Air', $this->booked($this->order())['service_name']);
        $o = $this->order(['payment_method' => 'prepaid']);
        $this->post_('shipments', ['order_id' => $o['id'], 'courier_service_id' => $svc['Test Air']['id']])->assertStatus(422)->assertJsonPath('errors.0.code', 'reason_required');
        $s = $this->post_('shipments', ['order_id' => $o['id'], 'courier_service_id' => $svc['Test Air']['id'], 'override_reason' => 'Gift'])->assertStatus(202)->json();
        $this->assertSame('Test Air', $s['service_name']);
        $this->assertTrue($s['decision']['is_manual_override']);
    }

    public function test_automation_runs_and_writes_every_step(): void
    {
        $this->company();
        $this->warehouse();
        $m = $this->get_('automation-meta')->assertOk()->json();
        $this->assertArrayHasKey('order.created', $m['triggers']);
        $this->post_('automation-rules', ['name' => 'x', 'trigger_event' => 'order.created', 'definition' => ['conditions' => [], 'actions' => [['type' => 'delete_everything']]]])->assertStatus(422);
        $r = $this->post_('automation-rules', ['name' => 'Big COD', 'trigger_event' => 'order.created', 'status' => 'active', 'definition' => ['conditions' => ['all' => [['field' => 'order.cod_amount', 'op' => 'gte', 'value' => 1000]]], 'actions' => [['type' => 'add_tag', 'tag' => 'big-cod'], ['type' => 'hold_order', 'reason' => 'Call first']]]])->assertCreated()->json();
        $o = $this->order();
        $o = $this->get_("orders/{$o['id']}")->json();
        $this->assertSame(['on_hold', ['big-cod']], [$o['status'], $o['tags']]);
        $run = $this->get_('automation-runs')->json('data.0');
        $this->assertSame('succeeded', $run['status']);
        $this->assertCount(2, collect($run['steps'])->where('type', 'action'));
        $small = $this->order(['total_minor' => 100], []);
        $this->assertSame('ready', $this->get_("orders/{$small['id']}")->json('status'));
        $x = $this->call_('PUT', "automation-rules/{$r['id']}", ['name' => 'Big COD', 'trigger_event' => 'order.created', 'definition' => ['conditions' => [], 'actions' => [['type' => 'add_tag', 'tag' => 'all']]]])->assertOk()->json();
        $this->assertSame(2, $x['version']);
    }

    public function test_webhooks_are_signed_retried_and_replayed(): void
    {
        $this->company();
        $this->warehouse();
        $got = [];
        $answer = 500;
        Http::fake(function (Request $r) use (&$got, &$answer) {
            $got[] = $r;

            return Http::response('x', $answer);
        });
        $this->post_('webhook-subscriptions', ['url' => 'https://erp.example.com/hook', 'topics' => ['order.nothing']])->assertStatus(422);
        $w = $this->post_('webhook-subscriptions', ['url' => 'https://erp.example.com/hook', 'topics' => ['order.created']])->assertCreated()->json();
        $this->order();
        $this->assertCount(1, $got);
        $sig = 'v1,'.base64_encode(hash_hmac('sha256', $got[0]->header('webhook-id')[0].'.'.$got[0]->header('webhook-timestamp')[0].'.'.$got[0]->body(), base64_decode(substr($w['signing_secret'], 6)), true));
        $this->assertSame($sig, $got[0]->header('webhook-signature')[0]);
        $this->assertStringNotContainsString('Meera', $got[0]->body());
        $d = $this->get_('webhook-deliveries')->json('data.0');
        $this->assertSame(['retrying', 500], [$d['status'], $d['last_response_status']]);
        $answer = 200;
        $this->travel(2)->minutes();
        $this->inside(fn () => DeliverWebhook::dispatch($d['id']));
        $this->assertSame('delivered', $this->get_("webhook-deliveries/{$d['id']}")->json('status'));
        $this->post_("webhook-deliveries/{$d['id']}/replay")->assertStatus(202);
        $this->assertCount(3, $got);
        $this->assertSame($got[0]->header('webhook-id'), $got[2]->header('webhook-id'), 'A replay keeps the event id, so receivers can spot it.');
        $n = $this->post_("webhook-subscriptions/{$w['id']}/rotate-secret")->assertOk()->json();
        $this->assertNotSame($w['signing_secret'], $n['signing_secret']);
        $this->order();
        $this->assertCount(2, explode(' ', end($got)->header('webhook-signature')[0]), 'The old secret still works for a day.');
    }

    public function test_order_file_import_keeps_good_rows(): void
    {
        $this->company();
        $this->warehouse();
        $csv = "Order ID,Customer,Mobile,Address,City,State,PIN,Payment,Item,Qty,Rate\nA1,Meera Nair,9876543210,\"Flat 4, Sea View\",Mumbai,Maharashtra,400050,COD,Tee,1,499\nA1,Meera Nair,9876543210,\"Flat 4, Sea View\",Mumbai,Maharashtra,400050,COD,Cap,2,199.50\nA2,Bad Row,9876543210,Street 1,Mumbai,Maharashtra,400050,COD,Tee,zero,499\n";
        $f = $this->call_('POST', 'files', ['file' => UploadedFile::fake()->createWithContent('orders.csv', $csv), 'for' => 'import', 'type' => 'orders'])->assertCreated()->json();
        $j = $this->post_('orders/import', ['type' => 'orders', 'file_key' => $f['file_key'], 'mapping' => $f['mapping']])->assertStatus(202)->json();
        $j = $this->get_("jobs/{$j['id']}")->json();
        $this->assertSame(['partly_failed', 1], [$j['status'], $j['failed']]);
        $o = $this->get_('orders')->json('data');
        $this->assertCount(1, $o);
        $this->assertSame([89800, 2], [$o[0]['total_minor'], count($o[0]['items'])]);
        $this->post_('orders/import', ['type' => 'orders', 'file_key' => $f['file_key']])->assertStatus(409);
        $this->post_('orders/import', ['type' => 'orders', 'file_key' => '../../.env'])->assertStatus(422);
    }

    public function test_reports_questions_invoices_and_settings(): void
    {
        $this->company();
        $this->warehouse();
        $this->sku();
        $o = $this->order(['notes' => '=cmd()']);
        $this->post_("orders/{$o['id']}/invoice")->assertStatus(409);
        $this->call_('PUT', 'settings', ['gstin' => 'BAD'])->assertStatus(422);
        $this->call_('PUT', 'settings', ['gstin' => '07AAACA1234A1Z5', 'legal_name' => 'Asha Retail', 'settings' => ['label_size' => 'A4']])->assertOk()->assertJsonPath('settings.label_size', 'A4');
        $i = $this->post_("orders/{$o['id']}/invoice")->assertCreated()->json();
        $this->assertSame([100000, 0], [$i['taxable_minor'] + $i['igst_minor'], $i['cgst_minor']]);
        $this->assertStringStartsWith('%PDF', $this->get($i['document']['url'])->streamedContent());
        $c = $this->post_("invoices/{$i['id']}/credit-note")->assertCreated()->json();
        $this->assertSame('credit_note', $c['type']);
        foreach (array_column($this->get_('report-types')->json('data'), 'type') as $t) {
            $this->post_('reports/preview', ['type' => $t])->assertOk();
            $r = $this->post_('reports', ['type' => $t])->assertStatus(202)->json();
            $this->assertSame('completed', $r['status'], $t);
            $this->get($r['url'])->assertOk();
        }
        foreach (['orders this month', 'RTO rate by courier last 30 days', 'COD due by courier', 'आज के ऑर्डर', 'failed deliveries by reason', 'shipping cost by state'] as $q) {
            $this->post_('analytics/ask', ['question' => $q])->assertOk();
        }
        $this->post_('analytics/ask', ['question' => 'weather?'])->assertStatus(422);
        $this->assertNotEmpty($this->get_('predictions')->json('data'));
    }

    public function test_stock_transfer_and_purchase_order(): void
    {
        $this->company();
        $a = $this->warehouse();
        $b = $this->warehouse(['code' => 'B', 'name' => 'B']);
        $s = $this->sku('TEE-M', 10, $a['id']);
        $t = $this->post_('stock-transfers', ['from_warehouse_id' => $a['id'], 'to_warehouse_id' => $b['id'], 'items' => [['sku_id' => $s['id'], 'quantity' => 4]]])->assertCreated()->json();
        $this->post_("stock-transfers/{$t['id']}/receive")->assertStatus(409);
        $this->post_("stock-transfers/{$t['id']}/send")->assertOk();
        $this->post_("stock-transfers/{$t['id']}/receive", ['received' => [$t['items'][0]['id'] => 3]])->assertOk();
        $l = collect($this->get_('inventory')->json('data'))->pluck('on_hand', 'warehouse_id');
        $this->assertSame([6, 3], [$l[$a['id']], $l[$b['id']]]);
        $v = $this->post_('vendors', ['code' => 'V1', 'name' => 'Mill'])->assertCreated()->json('id');
        $p = $this->post_('purchase-orders', ['vendor_id' => $v, 'warehouse_id' => $a['id'], 'items' => [['sku_id' => $s['id'], 'quantity' => 5, 'unit_cost_minor' => 100]]])->assertCreated()->json();
        $this->post_("purchase-orders/{$p['id']}/receive", ['items' => [['id' => $p['items'][0]['id'], 'quantity' => 6]]])->assertStatus(422);
        $this->post_("purchase-orders/{$p['id']}/receive", ['items' => [['id' => $p['items'][0]['id'], 'quantity' => 2]]])->assertOk()->assertJsonPath('status', 'partial');
        $this->post_('inventory/adjustments', ['sku_id' => $s['id'], 'warehouse_id' => $a['id'], 'quantity' => -99, 'reason' => 'adjustment'])->assertStatus(409);
    }

    public function test_erasing_a_buyer_keeps_the_money_records(): void
    {
        $this->company();
        $this->warehouse();
        $o = $this->order();
        $d = $this->post_('data-requests', ['phone' => '98765 43210', 'type' => 'erasure'])->assertCreated()->json();
        $this->post_("data-requests/{$d['id']}/close", ['status' => 'completed'])->assertOk();
        $x = $this->get_("orders/{$o['id']}")->json();
        $this->assertSame(['Erased', null, 100000], [$x['shipping_address']['name'], $x['shipping_address']['phone'], $x['total_minor']]);
    }

    public function test_scheduler_commands_run(): void
    {
        $this->company();
        foreach (['tick', 'track', 'watch', 'nightly', 'clean', 'rewrap'] as $c) {
            $this->artisan("auxoraship:$c")->assertSuccessful();
        }
        $this->artisan('auxoraship:retain')->assertSuccessful();
    }
}
