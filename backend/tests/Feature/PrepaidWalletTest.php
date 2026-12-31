<?php

namespace Tests\Feature;

use App\Models\OutboxEvent;
use App\Models\PrepaidEntry;
use App\Models\PrepaidHold;
use App\Models\PrepaidRecharge;
use App\Models\Shipment;
use App\Models\User;
use App\Modules\Prepaid\Prepaid;
use App\Modules\Prepaid\Recharges;
use App\Modules\Prepaid\Rules;
use App\Support\Actor;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The Delhivery answers have the shape of its document; Razorpay's too. No real call is made and no money moves. */
class PrepaidWalletTest extends TestCase
{
    private const RULES = ['enabled' => true, 'basis' => 'courier_rate', 'margin_bp' => 1000, 'margin_fixed_minor' => 200, 'gst_bp' => 1800, 'rto' => 'courier', 'cancel' => 'refund', 'min_recharge_minor' => 50000];

    private \Closure|array|null $book = null;

    private array $payments = [];

    private ?User $staff = null;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('platform_settings')->whereIn('code', ['wallet', 'razorpay'])->delete();
        Http::fake(function (Request $r) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            if (str_contains($r->url(), 'api.razorpay.com')) {
                if ($r->header('Authorization')[0] !== 'Basic '.base64_encode('rzp_test_abc:sec')) {
                    return Http::response(['error' => ['description' => 'Authentication failed']], 401);
                }

                return match (true) {
                    str_ends_with($path, '/payments') => Http::response(['count' => count($this->payments), 'items' => array_map(fn ($p) => $p + ['order_id' => explode('/', $path)[3], 'currency' => 'INR'], $this->payments)]),
                    $r->method() === 'POST' => Http::response(['id' => 'order_'.Str::random(14), 'amount' => $r['amount'], 'status' => 'created']),
                    default => Http::response(['count' => 0, 'items' => []]),
                };
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return match (true) {
                str_contains($path, 'pin-codes') => Http::response(['delivery_codes' => array_map(fn ($p) => ['postal_code' => ['pin' => (int) $p, 'pre_paid' => 'Y', 'cod' => 'Y', 'pickup' => 'Y', 'remarks' => '']], explode(',', $q['filter_codes']))]),
                str_contains($path, 'clientwarehouse') => Http::response(['success' => true, 'data' => ['name' => 'x']]),
                str_contains($path, 'invoice/charges') => Http::response([['total_amount' => 94.4, 'gross_amount' => 80, 'charge_COD' => 30, 'charged_weight' => 600, 'zone' => 'D']]),
                str_contains($path, 'cmu/create') => $this->book instanceof \Closure ? ($this->book)($r) : Http::response($this->book ?? ['success' => true, 'packages' => [['status' => 'Success', 'waybill' => '1490'.random_int(1000000000, 9999999999), 'refnum' => 'x', 'remarks' => ['']]], 'upload_wbn' => 'UPL1']),
                str_contains($path, 'p/edit') => Http::response(['status' => true, 'remark' => 'Shipment has been cancelled.']),
                str_contains($path, 'v1/packages') => Http::response(['Error' => 'No such waybill or Order Id found']),
                default => Http::response(['packages' => []]),
            };
        });
    }

    protected function tearDown(): void
    {
        // The rules belong to the whole server, so other tests must not meet them.
        DB::table('platform_settings')->whereIn('code', ['wallet', 'razorpay'])->delete();
        parent::tearDown();
    }

    private function rules(array $d = []): void
    {
        Rules::save($d + self::RULES, $this->user->id);
    }

    private function seller(): void
    {
        $this->company();
        $w = $this->warehouse(['name' => 'Delhi WH']);
        $this->sku('TEE-M', 50, $w['id']);
        $this->post_('integrations', ['connector_code' => 'delhivery', 'label' => 'Delhivery', 'environment' => 'live', 'credentials' => ['token' => 't-1', 'client_name' => 'ASHA']])->assertCreated();
        $this->rules();
    }

    private function money(int $amount): void
    {
        $this->inside(fn () => Prepaid::post('test:'.Str::random(8), 'recharge', $amount));
    }

    private function wallet(): array
    {
        return $this->get_('wallet')->assertOk()->json('wallet');
    }

    private function asStaff(string $method, string $path, array $d = [])
    {
        if (! $this->staff) {
            $this->staff = User::create(['email' => Str::lower(Str::random(12)).'@example.com', 'full_name' => 'Staff', 'password_hash' => 'x']);
            DB::connection('owner')->table('users')->where('id', $this->staff->id)->update(['is_platform_admin' => true]);
            $this->staff->refresh();
        }
        Tenancy::set(null);
        Actor::become(new Actor);

        return $this->actingAs($this->staff)->json($method, "/panel/platform/wallets$path", $d);
    }

    private function twoStep(): void
    {
        $this->asStaff('GET', '')->assertOk();
        DB::table('user_mfa_methods')->insert(['user_id' => $this->staff->id, 'type' => 'totp', 'secret_ciphertext' => '\\x00', 'confirmed_at' => now()]);
    }

    /** 94.40 to the courier; 10% is 9.44, plus 2.00, is 11.44; 18% GST on it is 2.06. */
    private const PRICE = 9440 + 1144 + 206;

    public function test_price_is_exact_and_fee_only_ignores_the_courier(): void
    {
        $r = ['margin_bp' => 1000, 'margin_fixed_minor' => 200, 'gst_bp' => 1800, 'basis' => 'courier_rate'];
        $this->assertSame(['courier_minor' => 9440, 'margin_minor' => 1144, 'gst_minor' => 206, 'total_minor' => self::PRICE], Rules::price($r, 9440));
        $this->assertSame(9440, Rules::price($r, 9440, false)['total_minor']);
        $this->assertSame(236, Rules::price(['basis' => 'fee_only'] + $r, 9440)['total_minor']);
    }

    public function test_switched_off_changes_nothing(): void
    {
        $this->seller();
        $this->rules(['enabled' => false]);
        $this->assertNull($this->get_('wallet')->json('wallet'));
        $this->assertSame('booked', $this->booked($this->order())['status']);
        $this->inside(fn () => $this->assertSame(0, PrepaidEntry::count() + PrepaidHold::count()));
    }

    public function test_no_balance_no_booking_and_nothing_is_left_behind(): void
    {
        $this->seller();
        $o = $this->order();
        $this->money(self::PRICE - 1);
        $this->post_('shipments', ['order_id' => $o['id']])->assertStatus(409)->assertJsonPath('code', 'wallet_low');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'cmu/create'));
        $this->assertSame(0, $this->wallet()['held_minor']);
        $this->money(1);
        $r = $this->post_('rates/compare', ['order_id' => $o['id'], 'origin' => ['postal_code' => '110001', 'country' => 'IN'], 'destination' => ['postal_code' => '400050', 'country' => 'IN'], 'packages' => [['weight_g' => 600, 'length_mm' => 200, 'width_mm' => 150, 'height_mm' => 100]], 'payment_method' => 'cod', 'cod_amount_minor' => 100000, 'declared_value_minor' => 100000, 'currency' => 'INR'])->assertOk();
        $this->assertSame(self::PRICE, $r->json('wallet.available_minor'));
        $this->assertSame(self::PRICE, collect($r->json('quotes'))->firstWhere('status', 'quoted')['wallet_price_minor'], 'The price shown is the price charged.');
        $s = $this->booked($o);
        $this->assertSame('booked', $s['status']);
        $this->assertSame(0, $this->wallet()['balance_minor']);
        $e = $this->get_('wallet/entries')->json('data.0');
        $this->assertSame([-self::PRICE, 0, 'shipment', $s['awb_numbers'][0]], [$e['amount_minor'], $e['balance_after_minor'], $e['type'], $e['awb_number']]);
        $this->assertCount(1, $this->get_('wallet/entries?q='.$s['awb_numbers'][0])->json('data'));
    }

    public function test_refused_booking_is_free_and_unclear_one_keeps_the_money_aside(): void
    {
        $this->seller();
        $this->money(self::PRICE);
        $this->book = ['success' => false, 'rmk' => 'Pincode not served', 'packages' => [['status' => 'Fail', 'waybill' => '', 'remarks' => ['Pincode not served']]]];
        $this->assertSame('booking_failed', $this->booked($this->order())['status']);
        $w = $this->wallet();
        $this->assertSame([self::PRICE, 0], [$w['balance_minor'], $w['held_minor']]);

        $this->book = fn () => Http::response('gateway timeout', 504);
        $s = $this->booked($this->order());
        $this->assertSame('booking_unknown', $s['status']);
        $w = $this->wallet();
        $this->assertSame([self::PRICE, self::PRICE, 0], [$w['balance_minor'], $w['held_minor'], $w['available_minor']]);
        $this->book = null;
        $this->post_('shipments', ['order_id' => $this->order()['id']])->assertStatus(409)->assertJsonPath('code', 'wallet_low');
        $this->post_("shipments/{$s['id']}/resolve", ['action' => 'not_booked', 'note' => 'Checked in the courier panel'])->assertOk();
        $this->assertSame(self::PRICE, $this->wallet()['available_minor']);
    }

    public function test_cancel_gives_back_once_and_only_if_the_rule_says_so(): void
    {
        $this->seller();
        $this->money(2 * self::PRICE);
        foreach (['refund' => 2 * self::PRICE, 'keep' => self::PRICE] as $rule => $left) {
            $this->rules(['cancel' => $rule]);
            $s = $this->booked($this->order());
            $this->post_("shipments/{$s['id']}/cancel")->assertStatus(202);
            $this->assertSame('cancelled', $this->get_("shipments/{$s['id']}")->json('status'));
            $this->assertSame($left, $this->wallet()['balance_minor'], $rule);
        }
    }

    public function test_exempt_company_goes_below_zero_and_test_shipments_cost_nothing(): void
    {
        $this->seller();
        $this->twoStep();
        $this->asStaff('POST', "/{$this->tenant}/mode", ['mode' => 'exempt'])->assertOk();
        $s = $this->booked($this->order());
        $this->assertSame('booked', $s['status']);
        $this->assertSame(-self::PRICE, $this->wallet()['balance_minor']);

        $this->company('Test only');
        $this->warehouse();
        $this->sku();
        $this->addTestCourier();
        $s = $this->booked($this->order());
        $this->assertTrue($s['is_test']);
        $this->assertSame(0, $this->wallet()['balance_minor']);
    }

    public function test_rto_may_go_below_zero_counts_once_and_warns(): void
    {
        $this->seller();
        $this->money(self::PRICE + 5000);
        $this->call_('PATCH', 'wallet', ['low_balance_minor' => 5000])->assertOk();
        $s = $this->booked($this->order());
        $this->inside(function () use ($s) {
            $x = Shipment::find($s['id']);
            Prepaid::rto($x, 8000, 'INR');
            Prepaid::rto($x, 8000, 'INR');
            $this->assertSame(1, OutboxEvent::where('event_type', 'wallet.low_balance')->count());
        });
        $this->assertSame(-3000, $this->wallet()['balance_minor']);
        $this->twoStep();
        $this->asStaff('POST', "/{$this->tenant}/entries", ['kind' => 'rto', 'amount_minor' => 100, 'reference' => 'B1', 'awb_number' => $s['awb_numbers'][0], 'note' => 'again'])->assertStatus(409);
        $this->asStaff('POST', "/{$this->tenant}/entries", ['kind' => 'extra_weight', 'amount_minor' => 700, 'reference' => 'B1', 'awb_number' => $s['awb_numbers'][0], 'note' => '1.2 kg'])->assertCreated()->assertJsonPath('balance_after_minor', -3700);
    }

    public function test_rules_need_every_answer_and_two_step(): void
    {
        $this->company();
        $this->asStaff('PUT', '/rules', self::RULES)->assertForbidden();
        $this->twoStep();
        $this->asStaff('PUT', '/rules', ['enabled' => true, 'basis' => 'courier_rate'])->assertStatus(409)->assertJsonPath('code', 'rules_missing');
        $this->asStaff('PUT', '/rules', ['gst_bp' => null] + self::RULES)->assertStatus(409);
        $this->asStaff('PUT', '/rules', self::RULES)->assertOk()->assertJsonPath('missing', []);
        // A normal owner reaches none of it.
        $this->actingAs($this->user)->json('GET', '/panel/platform/wallets')->assertForbidden();
        $this->actingAs($this->user)->json('POST', "/panel/platform/wallets/{$this->tenant}/entries", ['kind' => 'add', 'amount_minor' => 1, 'reference' => 'x', 'note' => 'x'])->assertForbidden();
        // Prices come from Auxoraship now.
        $this->post_('custom-connectors', ['name' => 'Mine', 'kind' => 'courier'])->assertForbidden()->assertJsonPath('code', 'prices_by_auxoraship');
    }

    public function test_bank_transfer_is_credited_once_over_all_companies(): void
    {
        $this->company();
        $this->rules();
        $this->twoStep();
        $utr = 'UTR'.Str::upper(Str::random(12));
        $d = ['kind' => 'bank_recharge', 'amount_minor' => 100000, 'reference' => $utr];
        $this->asStaff('POST', "/{$this->tenant}/entries", $d)->assertCreated();
        $this->asStaff('POST', "/{$this->tenant}/entries", ['reference' => strtolower($utr)] + $d)->assertStatus(422);
        $first = $this->tenant;
        $this->company('Second');
        $this->asStaff('POST', "/{$this->tenant}/entries", $d)->assertStatus(422);
        $this->assertSame(0, $this->wallet()['balance_minor']);
        $this->asStaff('POST', "/$first/entries", ['kind' => 'payout', 'amount_minor' => 100001, 'reference' => 'P1', 'note' => 'back'])->assertStatus(422);
        $this->asStaff('POST', '/'.Str::uuid().'/entries', $d)->assertNotFound();
    }

    public function test_online_recharge_counts_only_captured_money_and_only_once(): void
    {
        $this->company();
        $this->rules();
        $this->post_('wallet/recharges', ['amount_minor' => 50000])->assertStatus(409)->assertJsonPath('code', 'payment_off');
        $this->twoStep();
        $this->asStaff('PUT', '/razorpay', ['key_id' => 'rzp_test_abc', 'key_secret' => 'wrong'])->assertStatus(422);
        $out = $this->asStaff('PUT', '/razorpay', ['key_id' => 'rzp_test_abc', 'key_secret' => 'sec', 'webhook_secret' => 'hook-secret-77'])->assertOk();
        $this->assertStringNotContainsString('hook-secret-77', $out->getContent());
        $this->assertArrayNotHasKey('key_secret', $out->json('razorpay'));

        $this->post_('wallet/recharges', ['amount_minor' => 49999])->assertStatus(422);
        $x = $this->post_('wallet/recharges', ['amount_minor' => 50000])->assertCreated()->json();
        $order = $x['provider_order_id'];
        $this->post_("wallet/recharges/{$x['id']}/confirm", ['razorpay_payment_id' => 'pay_1', 'razorpay_signature' => 'forged'])->assertStatus(422);
        $ok = ['razorpay_payment_id' => 'pay_1', 'razorpay_signature' => hash_hmac('sha256', "$order|pay_1", 'sec')];
        $pay = 'pay_'.Str::random(14);
        foreach ([['status' => 'authorized', 'amount' => 50000], ['status' => 'captured', 'amount' => 49900]] as $p) {
            $this->payments = [$p + ['id' => $pay]];
            $this->post_("wallet/recharges/{$x['id']}/confirm", $ok)->assertOk()->assertJsonPath('status', 'created');
        }
        $this->payments = [['id' => $pay, 'status' => 'captured', 'amount' => 50000]];

        $body = json_encode(['event' => 'order.paid', 'payload' => ['payment' => ['entity' => ['id' => $pay, 'order_id' => $order]]]]);
        $hook = fn (string $sig) => $this->call('POST', '/public/razorpay', [], [], [], ['HTTP_X-Razorpay-Signature' => $sig, 'CONTENT_TYPE' => 'application/json'], $body);
        Tenancy::set(null);
        $hook('bad')->assertStatus(401);
        $hook(hash_hmac('sha256', $body, 'hook-secret-77'))->assertOk();
        $hook(hash_hmac('sha256', $body, 'hook-secret-77'))->assertOk();
        $this->post_("wallet/recharges/{$x['id']}/confirm", $ok)->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame(50000, $this->wallet()['balance_minor']);
    }

    public function test_lost_payment_is_found_by_the_scheduler(): void
    {
        $this->company();
        $this->rules();
        $this->twoStep();
        $this->asStaff('PUT', '/razorpay', ['key_id' => 'rzp_test_abc', 'key_secret' => 'sec'])->assertOk();
        $this->post_('wallet/recharges', ['amount_minor' => 60000])->assertCreated();
        $this->payments = [['id' => 'pay_'.Str::random(14), 'status' => 'captured', 'amount' => 60000]];
        $this->inside(function () {
            PrepaidRecharge::query()->update(['created_at' => now()->subMinutes(5)]);
            Recharges::watch();
            Recharges::watch();
        });
        $this->assertSame(60000, $this->wallet()['balance_minor']);
    }

    public function test_the_database_itself_protects_the_balance(): void
    {
        $this->company();
        $this->rules();
        $this->money(1000);
        $this->inside(function () {
            foreach (['update prepaid_wallets set balance_minor = 999999', 'update prepaid_entries set amount_minor = 5', 'delete from prepaid_entries', 'insert into prepaid_wallets (tenant_id, balance_minor) values (gen_random_uuid(), 5)'] as $sql) {
                try {
                    DB::transaction(fn () => DB::statement($sql));
                    $this->fail("Allowed: $sql");
                } catch (QueryException) {
                }
            }
            $this->assertSame(1000, Prepaid::wallet()->balance_minor);
        });
        $this->company('Other');
        $this->assertSame([], $this->get_('wallet/entries')->json('data'));
    }
}
