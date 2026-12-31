<?php

namespace Tests\Feature;

use App\Models\BookingAttempt;
use App\Models\CourierService;
use App\Models\IntegrationAccount;
use App\Models\Shipment;
use App\Modules\Connectors\Vault;
use App\Modules\Platform\Housekeeping;
use App\Modules\Shipments\BookingService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A live courier account, with answers in the shape of Delhivery's document. No real call is made. */
class DelhiveryTest extends TestCase
{
    private array $sent = [];

    private \Closure|array|null $book = null;

    private ?array $track = null;

    private ?array $found = null;

    private function fake(): void
    {
        Http::fake(function (Request $r) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            $this->sent[] = $path;
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            $pin = fn ($p) => ['postal_code' => ['pin' => (int) $p, 'pre_paid' => 'Y', 'cod' => 'Y', 'pickup' => 'Y', 'remarks' => '']];

            return match (true) {
                $r->header('Authorization')[0] !== 'Token secret-token-1' => Http::response(['detail' => 'Invalid token.'], 401),
                str_contains($path, 'pin-codes') => Http::response(['delivery_codes' => array_map($pin, explode(',', $q['filter_codes']))]),
                str_contains($path, 'clientwarehouse') => Http::response(['success' => true, 'data' => ['name' => 'x']]),
                str_contains($path, 'invoice/charges') => Http::response([['total_amount' => $q['md'] === 'S' ? 94.4 : 141.6, 'gross_amount' => $q['md'] === 'S' ? 80 : 120, 'charge_COD' => 30, 'charged_weight' => 600, 'zone' => 'D']]),
                str_contains($path, 'cmu/create') => $this->book instanceof \Closure ? ($this->book)($r) : Http::response($this->book ?? ['success' => true, 'packages' => [['status' => 'Success', 'waybill' => '1490'.random_int(1000000000, 9999999999), 'refnum' => 'x', 'remarks' => ['']]], 'upload_wbn' => 'UPL1']),
                str_contains($path, 'packing_slip') => Http::response(['packages' => []]),
                str_contains($path, 'fm/request') => Http::response(['pickup_id' => 8812]),
                str_contains($path, 'p/edit') => Http::response(['status' => true, 'remark' => 'Shipment has been cancelled.']),
                str_contains($path, 'p/update') => Http::response(['request_id' => 'UPL-9']),
                str_contains($path, 'v1/packages') => Http::response(isset($q['ref_ids']) ? ($this->found ?? ['Error' => 'No such waybill or Order Id found']) : ($this->track ?? ['Error' => 'none'])),
                default => Http::response('no', 404),
            };
        });
    }

    private function live(): array
    {
        $this->company();
        $this->fake();
        $w = $this->warehouse(['name' => 'Delhi WH']);
        $this->sku('TEE-M', 20, $w['id']);
        $a = $this->post_('integrations', ['connector_code' => 'delhivery', 'label' => 'Delhivery', 'environment' => 'live', 'credentials' => ['token' => 'secret-token-1', 'client_name' => 'ASHA']])->assertCreated()->json();
        $this->assertSame('active', $a['status']);

        return [$w, $a];
    }

    private static function scans(string $awb, array $list): array
    {
        return ['ShipmentData' => [['Shipment' => ['AWB' => $awb, 'Scans' => array_map(fn ($x) => ['ScanDetail' => ['Scan' => $x[0], 'ScanType' => $x[1], 'StatusCode' => $x[3] ?? 'X-1', 'Instructions' => $x[4] ?? '', 'ScannedLocation' => 'Mumbai_Hub', 'StatusDateTime' => $x[2]]], $list), 'Status' => []]]]];
    }

    public function test_wrong_token_is_reported_and_never_logged(): void
    {
        $this->company();
        $this->fake();
        $a = $this->post_('integrations', ['connector_code' => 'delhivery', 'label' => 'D', 'environment' => 'live', 'credentials' => ['token' => 'bad-token-xyz', 'client_name' => 'ASHA']])->assertCreated()->json();
        $this->assertSame('error', $a['status']);
        $this->assertStringNotContainsString('bad-token-xyz', $this->get_("integrations/{$a['id']}")->getContent());
        $this->assertStringNotContainsString('bad-token-xyz', $this->get_("integrations/{$a['id']}/requests")->getContent());
        $this->inside(function () use ($a) {
            $raw = \DB::table('integration_credentials')->where('integration_account_id', $a['id'])->selectRaw("encode(ciphertext,'escape') as c")->pluck('c')->implode('');
            $this->assertStringNotContainsString('bad-token-xyz', $raw);
            $this->assertSame('bad-token-xyz', Vault::get(IntegrationAccount::find($a['id']), 'api_key')['token']);
        });
    }

    public function test_booking_tracking_cod_and_freight_money(): void
    {
        [$w, $a] = $this->live();
        $o = $this->order();
        $s = $this->booked($o);
        $this->assertSame('booked', $s['status']);
        $this->assertFalse($s['is_test']);
        $awb = $s['awb_numbers'][0];
        $this->assertSame('auxoraship', $s['documents'][0]['source'], 'The courier had no label, so ours is printed with the real AWB.');

        $t = fn ($m) => now('Asia/Kolkata')->addMinutes($m)->format('Y-m-d\TH:i:s');
        $this->track = self::scans($awb, [['Manifested', 'UD', $t(1)], ['In Transit', 'UD', $t(2)], ['Dispatched', 'UD', $t(3)], ['Delivered', 'DL', $t(4)]]);
        $this->travel(10)->minutes();
        $this->post_("shipments/{$s['id']}/refresh-tracking")->assertStatus(202)->assertJsonPath('status', 'delivered');
        $n = count($this->get_("shipments/{$s['id']}")->json('events'));
        $this->post_("shipments/{$s['id']}/refresh-tracking");
        $this->assertCount($n, $this->get_("shipments/{$s['id']}")->json('events'), 'The same scans are stored once.');

        $bal = fn () => collect($this->get_('ledger-accounts')->json('data'))->pluck('balance_minor', 'code');
        $this->assertSame(100000, $bal()['1100'], 'The courier owes the COD.');
        $this->assertSame(0, array_sum(array_column($this->get_('ledger-entries')->json('data'), 'amount_minor')));

        // COD file: the courier pays ₹990 instead of ₹1,000.
        $up = fn (string $csv, string $type) => $this->call_('POST', 'files', ['file' => UploadedFile::fake()->createWithContent('f.csv', $csv), 'for' => 'import', 'type' => $type])->assertCreated()->json();
        $f = $up("Waybill,COD Amount\n$awb,\"990.00\"\n0000,abc\n", 'cod_remittance');
        $this->assertSame('Waybill', $f['mapping']['awb']);
        $j = $this->post_('cod-remittances/import', ['type' => 'cod_remittance', 'file_key' => $f['file_key'], 'mapping' => $f['mapping'], 'options' => ['integration_account_id' => $a['id'], 'provider_reference' => 'COD-1', 'remitted_on' => now()->toDateString()]])->assertStatus(202)->json();
        $this->assertSame(['partly_failed', 1], [$j['status'], $j['failed']]);
        $r = $this->get_('cod-remittances')->json('data.0');
        $this->assertSame(['partly_matched', 99000], [$r['status'], $r['net_minor']]);
        $this->post_("cod-remittances/{$r['id']}/received", ['bank_utr' => 'UTR9'])->assertOk();
        $this->post_("cod-remittances/{$r['id']}/received", ['bank_utr' => 'UTR9'])->assertStatus(409);
        $this->assertSame([1000, 99000], [$bal()['1100'], $bal()['1200']]);
        $this->post_('cod-remittances/import', ['type' => 'cod_remittance', 'file_key' => $f['file_key'], 'options' => ['integration_account_id' => $a['id'], 'provider_reference' => 'COD-2', 'remitted_on' => now()->toDateString()]])->assertStatus(409);

        // Bill: Delhivery charges for 1,500 g instead of 600 g.
        $f = $up("AWB,Amount,GST,Charged Weight\n$awb,150,27,1500\n$awb,150,27,1500\n", 'courier_invoice');
        $this->post_('courier-invoices/import', ['type' => 'courier_invoice', 'file_key' => $f['file_key'], 'mapping' => $f['mapping'], 'options' => ['integration_account_id' => $a['id'], 'invoice_number' => 'B-1', 'period_start' => now()->subDays(7)->toDateString(), 'period_end' => now()->toDateString()]])->assertStatus(202)->assertJsonPath('status', 'completed');
        $b = $this->get_('courier-invoices')->json('data.0');
        $lines = $this->get_("courier-invoices/{$b['id']}/lines")->json('data');
        $this->assertEqualsCanonicalizing(['mismatch', 'duplicate'], array_column($lines, 'match_status'));
        $wd = $this->get_('weight-discrepancies')->json('data.0');
        $this->assertSame(1500, $wd['charged_weight_g']);
        $this->post_("courier-invoices/{$b['id']}/approve")->assertStatus(409);
        $d = $this->post_("weight-discrepancies/{$wd['id']}/dispute", ['claimed_minor' => max(1, $wd['difference_minor']), 'note' => 'Photo shows 600 g'])->assertCreated()->json();
        $this->post_("disputes/{$d['id']}/settle", ['status' => 'accepted', 'settled_minor' => $d['claimed_minor']])->assertOk();
        $this->assertSame('won', $this->get_('weight-discrepancies')->json('data.0.status'));
        $run = $this->post_('reconciliations', ['type' => 'cod', 'period_start' => now('Asia/Kolkata')->subDays(30)->toDateString(), 'period_end' => now('Asia/Kolkata')->toDateString()])->assertStatus(202)->json();
        $this->assertSame(['completed', 1], [$run['status'], $run['mismatch_count']]);
        $this->assertSame(0, array_sum(array_column($this->get_('ledger-entries?limit=200')->json('data'), 'amount_minor')));
    }

    public function test_a_refused_booking_shows_the_reason_and_may_be_tried_again(): void
    {
        $this->live();
        $this->book = ['success' => false, 'packages' => [['status' => 'Fail', 'waybill' => '', 'remarks' => ['Client balance is low']]]];
        $s = $this->booked($this->order());
        $this->assertSame('booking_failed', $s['status']);
        $this->assertStringContainsString('balance is low', $s['booking_error']['message']);
        $this->book = null;
        $this->post_("shipments/{$s['id']}/book")->assertStatus(202)->assertJsonPath('status', 'booked');
    }

    public function test_a_timeout_never_books_twice(): void
    {
        $this->live();
        $this->book = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
        $s = $this->booked($this->order());
        $this->assertSame('booking_unknown', $s['status']);
        $this->assertSame([], $s['awb_numbers']);
        $calls = fn () => count(array_filter($this->sent, fn ($p) => str_contains($p, 'cmu/create')));
        $this->assertSame(1, $calls());
        $this->post_("shipments/{$s['id']}/book")->assertStatus(409);
        $this->post_("shipments/{$s['id']}/resolve", ['action' => 'ask'])->assertStatus(409);
        // Later Delhivery does know the reference: the same booking is confirmed, not made again.
        $this->found = ['ShipmentData' => [['Shipment' => ['AWB' => '14907777777777', 'ReferenceNo' => $s['attempts'][0]['idempotency_key']]]]];
        $this->post_("shipments/{$s['id']}/resolve", ['action' => 'ask'])->assertOk()->assertJsonPath('status', 'booked')->assertJsonPath('awb_numbers.0', '14907777777777');
        $this->assertSame(1, $calls());
    }

    public function test_a_worker_crash_during_booking_becomes_unknown_not_a_second_booking(): void
    {
        $this->live();
        $o = $this->order();
        $s = $this->post_('shipments', ['order_id' => $o['id'], 'book' => false])->assertStatus(202)->json();
        $this->inside(function () use ($s) {
            Shipment::where('id', $s['id'])->update(['status' => 'booking', 'courier_service_id' => CourierService::first()->id]);
            $a = BookingAttempt::create(['shipment_id' => $s['id'], 'attempt' => 1, 'status' => 'sent', 'idempotency_key' => $s['number'], 'provider_reference' => 'sending']);
            $this->travel(6)->minutes();
            BookingService::send($a);
            Housekeeping::tick();
            $this->assertSame('unknown', $a->refresh()->status);
        });
        $this->assertNotContains('/api/cmu/create.json', $this->sent);
    }

    public function test_ndr_actions_and_what_delhivery_cannot_do(): void
    {
        $this->live();
        $s = $this->booked($this->order());
        $t = fn ($m) => now('Asia/Kolkata')->addMinutes($m)->format('Y-m-d\TH:i:s');
        $this->track = self::scans($s['awb_numbers'][0], [['Dispatched', 'UD', $t(1)], ['Pending', 'UD', $t(2), 'EOD-11', 'Consignee not available']]);
        $this->travel(10)->minutes();
        $this->post_("shipments/{$s['id']}/refresh-tracking")->assertStatus(202)->assertJsonPath('status', 'ndr');
        $c = $this->get_('ndr-cases')->json('data.0');
        $this->assertNotContains('return_to_origin', $c['allowed_actions']);
        $this->post_("ndr-cases/{$c['id']}/actions", ['action' => 'reattempt'])->assertStatus(202)->assertJsonPath('status', 'sent');
        $this->post_("ndr-cases/{$c['id']}/actions", ['action' => 'return_to_origin'])->assertStatus(202)->assertJsonPath('status', 'unsupported');
    }

    public function test_webhook_needs_the_secret_and_counts_once(): void
    {
        [, $a] = $this->live();
        $s = $this->booked($this->order());
        $h = $this->post_("integrations/{$a['id']}/webhook-secret", ['action' => 'show'])->json();
        $path = parse_url($h['webhook_url'], PHP_URL_PATH);
        $body = ['Shipment' => ['AWB' => $s['awb_numbers'][0], 'Status' => ['Status' => 'Dispatched', 'StatusType' => 'UD', 'StatusCode' => 'X', 'StatusDateTime' => now('Asia/Kolkata')->addMinute()->format('Y-m-d\TH:i:s'), 'StatusLocation' => 'Mumbai']]];
        $this->travel(5)->minutes();
        $this->postJson($path, $body)->assertUnauthorized();
        $this->postJson($path, $body, ['Authorization' => 'wrong'])->assertUnauthorized();
        $this->assertSame('booked', $this->get_("shipments/{$s['id']}")->json('status'));
        $this->postJson($path, $body, ['Authorization' => $h['secret']])->assertOk();
        $this->postJson($path, $body, ['Authorization' => $h['secret']])->assertOk();
        $x = $this->get_("shipments/{$s['id']}")->json();
        $this->assertSame('out_for_delivery', $x['status']);
        $this->assertCount(1, $x['events']);
        $this->postJson('/hooks/'.str_repeat('a', 40), $body)->assertNotFound();
    }

    public function test_cancel_waits_for_the_courier_and_reverses_the_estimate(): void
    {
        $this->live();
        $s = $this->booked($this->order());
        $this->post_("shipments/{$s['id']}/cancel")->assertStatus(202);
        $this->assertSame('cancelled', $this->get_("shipments/{$s['id']}")->json('status'));
        $this->assertContains('/api/p/edit', $this->sent);
        foreach ($this->get_('ledger-accounts')->json('data') as $l) {
            $this->assertSame(0, $l['balance_minor'], $l['code']);
        }
    }

    public function test_a_courier_that_is_down_does_not_stop_the_price_comparison(): void
    {
        $this->live();
        $this->addTestCourier();
        $o = $this->order();
        Http::swap(new Factory);
        Http::fake(fn () => Http::response('Bad gateway', 502));
        $s = $this->post_('shipments', ['order_id' => $o['id'], 'book' => false])->json();
        $q = collect($this->post_("shipments/{$s['id']}/compare")->assertOk()->json('quotes'));
        $this->assertSame(2, $q->where('status', 'quoted')->count());
        $this->assertSame(2, $q->where('status', 'error')->count());
    }
}
