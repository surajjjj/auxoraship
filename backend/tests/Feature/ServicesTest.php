<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Shipment;
use App\Modules\Notifications\Notifier;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Messages, e-invoice, SFTP, sign-in for other apps and parcels abroad. Provider answers follow their documents; no real call is made. */
class ServicesTest extends TestCase
{
    /** @var list<Request> */
    private array $sent = [];

    private function fake(\Closure $answer): void
    {
        Http::fake(function (Request $r) use ($answer) {
            $this->sent[] = $r;
            $a = $answer($r);

            return is_array($a) ? Http::response($a) : ($a ?? Http::response(['message' => 'unknown'], 404));
        });
    }

    private function connect(string $code, array $credentials): array
    {
        $a = $this->post_('integrations', ['connector_code' => $code, 'label' => $code, 'environment' => 'live', 'credentials' => $credentials])->assertCreated()->json();
        $this->assertSame('active', $a['status'], json_encode($a));

        return $a;
    }

    private function approve(string $channel, string $code, string $id): void
    {
        $t = collect($this->get_('templates')->assertOk()->json('data'))->first(fn ($t) => $t['channel'] === $channel && $t['code'] === $code);
        $this->assertSame('draft', $t['status']);
        $this->call_('PUT', "templates/{$t['id']}", ['body' => $t['body'], 'provider_template_id' => $id, 'language' => 'en'])->assertOk()->assertJsonPath('status', 'approved');
    }

    private function tell(array $s, string $channel): Notification
    {
        return $this->inside(fn () => Notifier::buyer(Shipment::find($s['id']), 'out_for_delivery', [], $channel)->refresh());
    }

    public function test_sms_and_whatsapp_reach_the_buyer_only_with_an_approved_text(): void
    {
        $this->company();
        $this->warehouse();
        $this->fake(fn (Request $r) => match (true) {
            str_contains($r->url(), 'balance.php') => Http::response('1200'),
            str_contains($r->url(), 'msg91.com/api/v5/flow') => ['type' => 'success', 'message' => '3763636a'],
            str_contains($r->url(), 'graph.facebook.com') && $r->method() === 'GET' => ['id' => '111', 'display_phone_number' => '+91 98100 00000', 'verified_name' => 'Asha Store'],
            str_contains($r->url(), '/messages') => ['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.ABC']]],
            default => null,
        });
        $s = $this->post_('shipments', ['order_id' => $this->order()['id'], 'book' => false])->json();
        $this->assertSame('suppressed', $this->tell($s, 'sms')->status);
        $this->connect('msg91', ['authkey' => 'key-secret-1', 'sender' => 'ASHAST']);
        $this->assertSame('There is no approved template.', $this->tell($s, 'sms')->error);
        $this->approve('sms', 'out_for_delivery', 'flow123');
        $n = $this->tell($s, 'sms');
        $this->assertSame(['sent', '3763636a'], [$n->status, $n->provider_message_id], (string) $n->error);
        $sms = end($this->sent);
        $this->assertSame('919876543210', $sms['recipients'][0]['mobiles']);
        $this->assertStringNotContainsString('9876543210', $this->get_('integrations')->getContent());

        $a = $this->connect('whatsapp_cloud', ['phone_number_id' => '111', 'token' => 'tok', 'app_secret' => 'shh']);
        $this->approve('whatsapp', 'out_for_delivery', 'out_for_delivery');
        $n = $this->tell($s, 'whatsapp');
        $this->assertSame(['sent', 'wamid.ABC'], [$n->status, $n->provider_message_id], (string) $n->error);
        $wa = end($this->sent);
        $this->assertSame('out_for_delivery', $wa['template']['name']);
        $this->assertCount(4, $wa['template']['components'][0]['parameters']);

        $hook = parse_url($this->get_("integrations/{$a['id']}")->json('webhook_url'), PHP_URL_PATH);
        $secret = $this->post_("integrations/{$a['id']}/webhook-secret", ['action' => 'show'])->json('secret');
        $this->get($hook.'?hub_mode=subscribe&hub_challenge=42&hub_verify_token=wrong')->assertForbidden();
        $this->assertSame('42', $this->get($hook.'?hub_mode=subscribe&hub_challenge=42&hub_verify_token='.urlencode($secret))->assertOk()->getContent());
        $say = function (string $status, string $key) use ($hook) {
            $b = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.ABC', 'status' => $status]]]]]]]]);

            return $this->call('POST', $hook, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $b, $key)], $b);
        };
        $say('read', 'forged')->assertUnauthorized();
        $this->assertSame('sent', $this->inside(fn () => $n->refresh()->status));
        $say('read', 'shh')->assertOk();
        $say('delivered', 'shh')->assertOk();
        $this->assertSame('read', $this->inside(fn () => $n->refresh()->status), 'A late "delivered" must not replace "read"');
    }

    public function test_other_apps_sign_in_with_oauth(): void
    {
        $this->company('App Maker');
        $app = $this->post_('oauth-apps', ['name' => 'Book Keeper', 'environment' => 'live', 'redirect_uris' => ['https://app.example.com/back'], 'scopes' => ['orders:read', 'orders:write']])->assertCreated()->json();
        $this->post_('oauth-apps', ['name' => 'X', 'environment' => 'live', 'redirect_uris' => ['http://app.example.com/back'], 'scopes' => ['orders:read']])->assertUnprocessable();
        $this->post_('oauth-apps', ['name' => 'X', 'environment' => 'live', 'redirect_uris' => ['https://app.example.com/back'], 'scopes' => ['admin:write']])->assertUnprocessable();
        $this->company('Shop');
        $this->warehouse();
        $o = $this->order();
        $verifier = Str::random(64);
        $ask = ['client_id' => $app['client_id'], 'redirect_uri' => 'https://app.example.com/back', 'response_type' => 'code', 'scope' => 'orders:read', 'state' => 'xyz', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), 'code_challenge_method' => 'S256'];
        $this->get_('oauth/consent?'.http_build_query($ask))->assertOk()->assertJsonPath('app.company', 'App Maker')->assertJsonPath('scopes.0.you_have_it', true);
        $this->get_('oauth/consent?'.http_build_query(['redirect_uri' => 'https://evil.example.com/'] + $ask))->assertUnprocessable();
        $this->get_('oauth/consent?'.http_build_query(['scope' => 'orders:read finance:read'] + $ask))->assertUnprocessable();
        $this->assertStringContainsString('error=access_denied', $this->post_('oauth/consent', $ask + ['allow' => false])->assertOk()->json('redirect_to'));
        $code = function () use ($ask) {
            parse_str(parse_url($this->post_('oauth/consent', $ask + ['allow' => true])->assertOk()->json('redirect_to'), PHP_URL_QUERY), $q);
            $this->assertSame('xyz', $q['state']);

            return $q['code'];
        };
        $token = fn (array $d) => $this->postJson('/oauth/token', $d + ['client_id' => $app['client_id'], 'client_secret' => $app['client_secret'], 'redirect_uri' => $ask['redirect_uri'], 'code_verifier' => $verifier]);
        $c = $code();
        $token(['grant_type' => 'authorization_code', 'code' => $c, 'client_secret' => 'wrong'])->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
        $token(['grant_type' => 'authorization_code', 'code' => $c, 'code_verifier' => 'wrong'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $t = $token(['grant_type' => 'authorization_code', 'code' => $c])->assertOk()->json();
        $token(['grant_type' => 'authorization_code', 'code' => $c])->assertStatus(400);
        $this->key = $t['access_token'];
        $this->get_("orders/{$o['id']}")->assertOk();
        $this->post_('orders', self::orderData())->assertForbidden();
        $new = $token(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token']])->assertOk()->json();
        $this->key = $new['access_token'];
        $this->get_('orders')->assertOk();
        // A stolen, already used refresh token ends the whole access.
        $token(['grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token']])->assertStatus(400);
        $this->get_('orders')->assertUnauthorized();
        $token(['grant_type' => 'refresh_token', 'refresh_token' => $new['refresh_token']])->assertStatus(400);
        $this->key = null;
        $this->assertCount(0, $this->get_('oauth-grants')->json('data'));

        $t = $token(['grant_type' => 'authorization_code', 'code' => $code()])->assertOk()->json();
        $g = $this->get_('oauth-grants')->assertOk()->json('data');
        $this->assertSame('Book Keeper', $g[0]['name']);
        $this->call_('DELETE', "oauth-grants/{$g[0]['id']}")->assertNoContent();
        $this->key = $t['access_token'];
        $this->get_('orders')->assertUnauthorized();
        $this->key = null;
        $t = $token(['grant_type' => 'authorization_code', 'code' => $code()])->assertOk()->json();
        $this->postJson('/oauth/revoke', ['client_id' => $app['client_id'], 'client_secret' => $app['client_secret'], 'token' => $t['refresh_token']])->assertOk();
        $this->key = $t['access_token'];
        $this->get_('orders')->assertUnauthorized();
    }

    private function invoiced(array $order = [], array $to = []): array
    {
        $o = $this->order($order, $to);

        return $this->post_("orders/{$o['id']}/invoice")->assertSuccessful()->json();
    }

    public function test_business_invoice_gets_an_irn_and_a_plain_one_does_not(): void
    {
        $this->company();
        $this->call_('PUT', 'settings', ['name' => 'Asha Store', 'legal_name' => 'Asha Retail LLP', 'gstin' => '07AAAAA0000A1Z5'])->assertOk();
        $this->warehouse();
        $this->sku();
        $irn = str_repeat('ab', 32);
        $mode = 'ok';
        $this->fake(function (Request $r) use ($irn, &$mode) {
            return match (true) {
                str_contains($r->url(), '/Invoice/irn/') => [['Success' => 'N', 'ErrorDetails' => [['error_code' => '2148', 'error_message' => 'IRN not found']]]],
                str_ends_with($r->url(), '/Invoice/') => match ($mode) {
                    'down' => Http::response('', 503), 'bad' => ['Success' => 'N', 'ErrorDetails' => [['error_code' => '3028', 'error_message' => 'GSTIN is not valid']]],
                    default => ['Success' => 'Y', 'AckNo' => 112010036563310, 'AckDt' => '2026-12-31 10:15:00', 'Irn' => $irn, 'SignedQRCode' => 'eyJ.qr.code'],
                },
                str_ends_with($r->url(), '/Cancel') => ['Success' => 'Y', 'Irn' => $irn, 'CancelDate' => '2026-12-31 11:00:00'],
                default => null,
            };
        });
        $this->connect('cleartax', ['url' => 'https://api.example.com', 'token' => 'tok', 'gstin' => '07AAAAA0000A1Z5']);
        $plain = $this->invoiced();
        $this->assertNull($plain['e_invoice']);
        $this->post_("invoices/{$plain['id']}/irn")->assertConflict();

        $mode = 'down';
        $b = $this->invoiced(['buyer_gstin' => '27BBBBB1111B1Z5']);
        $this->assertSame('unknown', $b['e_invoice']['status']);
        $mode = 'bad';
        $this->post_("invoices/{$b['id']}/irn")->assertOk()->assertJsonPath('e_invoice.status', 'rejected')->assertJsonPath('e_invoice.error', '3028 GSTIN is not valid');
        $mode = 'ok';
        $x = $this->post_("invoices/{$b['id']}/irn")->assertOk()->assertJsonPath('e_invoice.irn', $irn)->json();
        $this->assertNotNull($x['document']);
        $sent = collect($this->sent)->filter(fn ($r) => str_ends_with($r->url(), '/Invoice/'))->last()->data();
        $sent = array_is_list($sent) ? $sent[0] : $sent;
        $v = $sent['ValDtls'];
        $this->assertSame(['B2B', 'INV', '27BBBBB1111B1Z5', '27', '07'], [$sent['TranDtls']['SupTyp'], $sent['DocDtls']['Typ'], $sent['BuyerDtls']['Gstin'], $sent['BuyerDtls']['Pos'], $sent['SellerDtls']['Stcd']]);
        $this->assertEqualsWithDelta($v['TotInvVal'], $v['AssVal'] + $v['CgstVal'] + $v['SgstVal'] + $v['IgstVal'], 0.001);
        $this->assertEqualsWithDelta($v['TotInvVal'], array_sum(array_column($sent['ItemList'], 'TotItemVal')), 0.001);
        $this->assertEquals(0, $v['CgstVal']);
        $n = count($this->sent);
        $this->post_("invoices/{$b['id']}/irn")->assertOk();
        $this->assertCount($n, $this->sent, 'A registered invoice is not sent again');
        $this->post_("invoices/{$b['id']}/irn/cancel", ['reason' => '1', 'text' => 'Wrong buyer'])->assertOk()->assertJsonPath('status', 'cancelled')->assertJsonPath('e_invoice.status', 'cancelled');
    }

    public function test_a_parcel_abroad_needs_its_papers_and_an_international_service(): void
    {
        $this->company();
        $this->warehouse();
        $this->addTestCourier();
        $this->call_('PUT', 'settings', ['name' => 'Asha Store', 'gstin' => '07AAAAA0000A1Z5'])->assertOk();
        $this->post_('products', ['name' => 'Cotton tee', 'hsn_code' => '61091000', 'tax_rate_bp' => 500, 'origin_country' => 'IN', 'customs_description' => 'Cotton knitted T-shirt', 'skus' => [['code' => 'TEE-M', 'weight_g' => 300]]])->assertCreated();
        $abroad = ['name' => 'Sam Lee', 'phone' => '+14155550123', 'line1' => '500 Market Street', 'line2' => null, 'city' => 'San Francisco', 'state' => 'California', 'postal_code' => '94105', 'country' => 'US'];
        $o = $this->order(['payment_method' => 'prepaid', 'cod_amount_minor' => 0], $abroad);
        $q = collect($this->post_('rates/compare', ['order_id' => $o['id'], 'origin' => ['postal_code' => '110001', 'country' => 'IN'], 'destination' => ['postal_code' => '94105', 'country' => 'US'], 'payment_method' => 'prepaid', 'declared_value_minor' => 100000, 'currency' => 'INR', 'packages' => [['weight_g' => 700, 'length_mm' => 200, 'width_mm' => 150, 'height_mm' => 50]]])->assertOk()->json('quotes'));
        $this->assertSame(['Test Abroad'], $q->where('status', 'quoted')->pluck('service_name')->all());
        $home = collect($this->post_('rates/compare', ['origin' => ['postal_code' => '110001', 'country' => 'IN'], 'destination' => ['postal_code' => '400050', 'country' => 'IN'], 'payment_method' => 'prepaid', 'declared_value_minor' => 100000, 'currency' => 'INR', 'packages' => [['weight_g' => 700, 'length_mm' => 200, 'width_mm' => 150, 'height_mm' => 50]]])->json('quotes'));
        $this->assertNotContains('Test Abroad', $home->pluck('service_name'));
        $this->post_('shipments', ['order_id' => $o['id']])->assertConflict()->assertJsonPath('code', 'customs_incomplete');
        $this->call_('PUT', 'settings', ['name' => 'Asha Store', 'settings' => ['export' => ['iec' => 'AAAAA0000A', 'terms' => 'DDP', 'lut' => 'AD070326000001A']]])->assertOk();
        $s = $this->booked($o);
        $this->assertSame('booked', $s['status']);
        $types = collect($this->get_("shipments/{$s['id']}/documents")->assertOk()->json('data'))->pluck('type')->sort()->values()->all();
        $this->assertSame(['customs', 'label'], $types);
        $i = $this->post_("orders/{$o['id']}/invoice")->assertSuccessful()->json();
        $this->assertSame(0, $i['igst_minor']);
        $this->assertStringStartsWith('96-', $i['place_of_supply']);
        $this->assertTrue($i['e_invoice_needed']);
    }

    public function test_files_come_in_from_a_real_sftp_server(): void
    {
        if (! is_executable('/usr/sbin/sshd') || posix_geteuid() !== 0) {
            $this->markTestSkipped('Needs sshd and root.');
        }
        config(['auxoraship.allow_private_urls' => true]);
        $dir = sys_get_temp_dir().'/sftp-'.Str::random(8);
        mkdir("$dir/in", 0755, true);
        @mkdir('/run/sshd', 0755);
        exec("ssh-keygen -q -t ed25519 -N '' -f $dir/host && ssh-keygen -q -t ed25519 -N '' -f $dir/user && cp $dir/user.pub $dir/keys");
        $port = random_int(20000, 40000);
        file_put_contents("$dir/conf", "Port $port\nListenAddress 127.0.0.1\nHostKey $dir/host\nPidFile $dir/pid\nAuthorizedKeysFile $dir/keys\nStrictModes no\nPermitRootLogin prohibit-password\nSubsystem sftp internal-sftp\n");
        exec("/usr/sbin/sshd -f $dir/conf");
        try {
            $this->company();
            $this->warehouse();
            file_put_contents("$dir/in/good.csv", "SKU,Product name,HSN,GST %\nSF-1,Bag,4202,18\n");
            file_put_contents("$dir/in/bad.csv", "Colour\nRed\n");
            file_put_contents("$dir/in/new.csv", "SKU,Product name\nSF-2,Cap\n");
            touch("$dir/in/good.csv", time() - 300);
            touch("$dir/in/bad.csv", time() - 200);
            $a = $this->connect('sftp', ['host' => "127.0.0.1:$port", 'username' => 'root', 'private_key' => file_get_contents("$dir/user"), 'folder' => "$dir/in", 'type' => 'products']);
            $this->post_("integrations/{$a['id']}/sync")->assertStatus(202);
            $this->assertSame(['SF-1'], collect($this->get_('products')->json('data'))->flatMap(fn ($p) => array_column($p['skus'], 'code'))->all());
            $this->assertCount(1, glob("$dir/in/done/*good.csv"));
            $this->assertCount(1, glob("$dir/in/failed/*bad.csv"));
            $this->assertFileExists("$dir/in/new.csv"); // Still fresh, so it may be uploading.
            $run = $this->get_("integrations/{$a['id']}")->json('syncs.0');
            $this->assertSame('partial', $run['status']);
            // Another machine on the same address gets nothing.
            exec("kill $(cat $dir/pid); rm $dir/host $dir/host.pub; ssh-keygen -q -t ed25519 -N '' -f $dir/host; sleep 0.3; /usr/sbin/sshd -f $dir/conf");
            $t = $this->post_("integrations/{$a['id']}/test")->json();
            $this->assertFalse($t['succeeded']);
            $this->assertStringContainsString('different key', json_encode($t));
        } finally {
            exec("kill $(cat $dir/pid)");
            exec("rm -rf $dir");
        }
        Storage::disk('local')->assertExists([]);
    }
}
