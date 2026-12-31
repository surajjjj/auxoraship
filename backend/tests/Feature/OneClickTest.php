<?php

namespace Tests\Feature;

use App\Models\IntegrationAccount;
use App\Models\Notification;
use App\Models\User;
use App\Modules\Connectors\PlatformApps;
use App\Modules\Connectors\Registry;
use App\Modules\Connectors\Services\Smtp;
use App\Modules\Connectors\Vault;
use App\Modules\Notifications\SendEmail;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Connecting by signing in at the provider. Answers follow the official documents; no real call is made. */
class OneClickTest extends TestCase
{
    /** @var list<Request> */
    private array $sent = [];

    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['auxoraship.panel_url' => 'https://panel.example.com', 'auxoraship.public_url' => 'https://panel.example.com', 'auxoraship.allow_private_urls' => true]);
        Http::fake(function (Request $r) {
            $this->sent[] = $r;
            foreach ($this->answers as $part => $a) {
                if (str_contains($r->url(), $part)) {
                    $a = $a instanceof \Closure ? $a($r) : $a;

                    return is_array($a) ? Http::response($a) : $a;
                }
            }

            return Http::response(['message' => 'no answer for '.$r->url()], 404);
        });
    }

    protected function tearDown(): void
    {
        DB::table('platform_apps')->delete();
        parent::tearDown();
    }

    private function app_(string $code, array $c): void
    {
        PlatformApps::save($code, $c, $this->user->id);
    }

    private function start(string $code, array $d = []): array
    {
        $url = $this->post_('connect/start', ['connector_code' => $code] + $d)->assertOk()->json('url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return [strtok($url, '?'), $q];
    }

    private function finish(array $answer)
    {
        return $this->post_('connect/finish', ['answer' => $answer]);
    }

    private function last(string $part): ?Request
    {
        return array_last(array_filter($this->sent, fn ($r) => str_contains($r->url(), $part)));
    }

    private function shopify(string $shop = 'asha.myshopify.com'): void
    {
        $this->app_('shopify', ['client_id' => 'cid', 'client_secret' => 'sec']);
        $n = 0;
        $this->answers = ['/admin/oauth/access_token' => function () use (&$n) {
            $n++;

            return ['access_token' => "shpat_$n", 'expires_in' => 3600, 'refresh_token' => "shprt_$n", 'refresh_token_expires_in' => 7776000];
        }, 'graphql.json' => fn ($r) => str_contains($r['query'], 'webhookSubscriptionCreate') ? ['data' => ['webhookSubscriptionCreate' => ['userErrors' => [], 'webhookSubscription' => ['id' => 'w1']]]]
            : ['data' => ['shop' => ['name' => 'Asha', 'myshopifyDomain' => $shop], 'currentAppInstallation' => ['accessScopes' => [['handle' => 'read_orders'], ['handle' => 'write_merchant_managed_fulfillment_orders']]]]]];
    }

    private function signed(array $q): array
    {
        ksort($q);

        return $q + ['hmac' => hash_hmac('sha256', implode('&', array_map(fn ($k, $v) => "$k=$v", array_keys($q), $q)), 'sec')];
    }

    public function test_shopify_with_one_click(): void
    {
        $this->company();
        $this->post_('connect/start', ['connector_code' => 'shopify', 'shop' => 'asha'])->assertConflict()->assertJsonPath('code', 'one_click_off');
        $this->shopify();
        $this->post_('connect/start', ['connector_code' => 'shopify', 'shop' => 'evil.example.com'])->assertStatus(422);
        [$at, $q] = $this->start('shopify', ['shop' => 'https://asha.myshopify.com/admin']);
        $this->assertSame(['https://asha.myshopify.com/admin/oauth/authorize', 'cid', 'https://panel.example.com/connect/callback'], [$at, $q['client_id'], $q['redirect_uri']]);
        $answer = $this->signed(['code' => 'c1', 'shop' => 'asha.myshopify.com', 'state' => $q['state'], 'timestamp' => '1']);

        // Another person cannot finish this attempt, and trying does not use it up.
        [$me, $mine] = [$this->user, $this->tenant];
        $this->company('Other');
        $this->finish($answer)->assertConflict()->assertJsonPath('code', 'attempt_ended');
        [$this->user, $this->tenant] = [$me, $mine];

        $a = $this->finish($answer)->assertOk()->assertJsonPath('status', 'active')->assertJsonPath('via_app', true)->assertJsonPath('fields', [])->json();
        $this->assertSame('1', (string) $this->last('access_token')['expiring']);
        $this->finish($answer)->assertConflict();
        $this->call_('PATCH', "integrations/{$a['id']}", ['credentials' => ['client_id' => 'x']])->assertConflict();
        $this->assertStringNotContainsString('shpat_', json_encode($this->get_("integrations/{$a['id']}")->json()).json_encode($this->get_("integrations/{$a['id']}/requests")->json()));

        // After an hour the token is renewed, and both new tokens are kept.
        $this->travel(2)->hours();
        $this->post_("integrations/{$a['id']}/test")->assertOk()->assertJsonPath('succeeded', true);
        $this->assertSame(['refresh_token', 'shprt_1'], [$this->last('access_token')['grant_type'], $this->last('access_token')['refresh_token']]);
        $this->assertSame('shpat_2', $this->last('graphql')->header('X-Shopify-Access-Token')[0]);
        $this->assertSame('shprt_2', $this->inside(fn () => Vault::get(IntegrationAccount::find($a['id']), 'oauth_refresh')));

        // The same store again renews the login and makes no second account.
        [, $q] = $this->start('shopify', ['shop' => 'asha']);
        $this->finish($this->signed(['code' => 'c2', 'shop' => 'asha.myshopify.com', 'state' => $q['state']]))->assertOk()->assertJsonPath('id', $a['id']);
        // Another store cannot replace this one by accident.
        [, $q] = $this->start('shopify', ['shop' => 'second', 'integration_id' => $a['id']]);
        $this->finish($this->signed(['code' => 'c3', 'shop' => 'second.myshopify.com', 'state' => $q['state']]))->assertConflict()->assertJsonPath('code', 'other_account');

        // An app removed in Shopify: the account shows the problem and asks to connect again.
        $this->answers = ['/admin/oauth/access_token' => Http::response(['error' => 'invalid_grant'], 401)];
        $this->travel(2)->hours();
        $this->post_("integrations/{$a['id']}/test")->assertJsonPath('succeeded', false);
        $this->assertStringContainsString('Connect the store again', $this->get_("integrations/{$a['id']}")->assertJsonPath('status', 'error')->json('last_error'));
    }

    public function test_a_forged_or_refused_answer_connects_nothing(): void
    {
        $this->company();
        $this->shopify();
        [, $q] = $this->start('shopify', ['shop' => 'asha']);
        $this->finish(['code' => 'c', 'shop' => 'asha.myshopify.com', 'state' => $q['state'], 'hmac' => str_repeat('a', 64)])->assertConflict()->assertJsonPath('code', 'bad_signature');
        [, $q] = $this->start('shopify', ['shop' => 'asha']);
        $this->finish(['state' => $q['state'], 'error' => 'access_denied'])->assertConflict()->assertJsonPath('code', 'not_allowed');
        [, $q] = $this->start('shopify', ['shop' => 'asha']);
        $this->travel(16)->minutes();
        $this->finish($this->signed(['code' => 'c', 'shop' => 'asha.myshopify.com', 'state' => $q['state']]))->assertConflict();
        $this->app_('wix', ['app_id' => 'wx', 'app_secret' => 'ws']);
        [, $q] = $this->start('wix');
        parse_str(parse_url($q['postInstallationUrl'], PHP_URL_QUERY), $s);
        $this->finish(['state' => $s['state'], 'instanceId' => 'site-1', 'signedInstance' => 'AAAA.'.base64_encode('{"instanceId":"site-1"}')])->assertConflict();
        $this->assertSame([], $this->sent);
        $this->get_('integrations')->assertJsonCount(0, 'data');
    }

    public function test_woocommerce_needs_nothing_from_us(): void
    {
        $this->company();
        $this->answers = ['/orders' => Http::response([], 200), '/webhooks' => ['id' => 1]];
        [$at, $q] = $this->start('woocommerce', ['url' => 'shop.example.com/']);
        $this->assertSame(['https://shop.example.com/wc-auth/v1/authorize', 'read_write', 'https://panel.example.com/public/connect/woocommerce'], [$at, $q['scope'], $q['callback_url']]);
        $key = ['key_id' => 1, 'user_id' => $q['user_id'], 'consumer_key' => 'ck_1', 'consumer_secret' => 'cs_1', 'key_permissions' => 'read_write'];
        $this->postJson('/public/connect/woocommerce', ['user_id' => 'wrong'] + $key)->assertNotFound();
        $this->postJson('/public/connect/woocommerce', $key)->assertOk();
        $this->postJson('/public/connect/woocommerce', ['consumer_key' => 'ck_evil'] + $key)->assertNotFound();
        $a = $this->finish(['state' => $q['user_id'], 'success' => '1', 'user_id' => $q['user_id']])->assertOk()->assertJsonPath('status', 'active')->assertJsonPath('label', 'shop.example.com')->assertJsonPath('via_app', false)->json();
        $this->assertSame('Basic '.base64_encode('ck_1:cs_1'), $this->last('/orders')->header('Authorization')[0]);
        // The browser came back, but the store never sent a key.
        [, $q] = $this->start('woocommerce', ['url' => 'https://shop.example.com']);
        $this->finish(['state' => $q['user_id'], 'success' => '1'])->assertConflict()->assertJsonPath('code', 'no_key');
        $this->assertSame('active', $this->get_("integrations/{$a['id']}")->json('status'));
    }

    public function test_amazon_marketplace_and_shipping(): void
    {
        $this->company();
        $this->warehouse();
        $lwa = ['client_id' => 'lwa', 'client_secret' => 'ls', 'stage' => 'draft'];
        $this->app_('amazon_seller', ['application_id' => 'amzn1.sp.solution.1'] + $lwa);
        $this->app_('amazon_shipping', ['authorize_url' => 'https://ship.amazon.in/authorize/amzn1.sp.solution.2'] + $lwa);
        $this->answers = ['auth/o2/token' => ['access_token' => 'Atza', 'refresh_token' => 'Atzr', 'expires_in' => 3600], '/orders/2026-01-01/orders' => ['orders' => []], '/accessPoints' => ['payload' => []]];
        foreach (['amazon_seller' => 'https://sellercentral.amazon.in/apps/authorize/consent', 'amazon_shipping' => 'https://ship.amazon.in/authorize/amzn1.sp.solution.2'] as $code => $page) {
            [$at, $q] = $this->start($code);
            $this->assertSame([$page, 'beta'], [$at, $q['version']]);
            $a = $this->finish(['state' => $q['state'], 'selling_partner_id' => 'A1SELLER', 'spapi_oauth_code' => 'cc'])->assertOk()->assertJsonPath('status', 'active')->json();
            $this->assertSame(['authorization_code', 'cc'], [$this->last('o2/token')['grant_type'], $this->last('o2/token')['code']]);
            $this->travel(2)->hours();
            $this->post_("integrations/{$a['id']}/test")->assertJsonPath('succeeded', true);
            $this->assertSame(['refresh_token', 'Atzr', 'lwa'], [$this->last('o2/token')['grant_type'], $this->last('o2/token')['refresh_token'], $this->last('o2/token')['client_id']]);
        }
    }

    public function test_flipkart_wix_and_bigcommerce(): void
    {
        $this->company();
        $this->app_('flipkart', ['app_id' => 'fk', 'app_secret' => 'fs']);
        $this->app_('wix', ['app_id' => 'wx', 'app_secret' => 'ws']);
        $this->app_('bigcommerce', ['client_id' => 'bc', 'client_secret' => 'bs']);
        $this->answers = ['flipkart.net/oauth-service' => ['access_token' => 'fk-a', 'refresh_token' => 'fk-r', 'expires_in' => 5184000], 'shipments/filter' => ['shipments' => []],
            'wixapis.com/oauth2/token' => ['access_token' => 'wix-a', 'expires_in' => 14400], 'ecom/v1/orders/search' => ['orders' => []],
            'login.bigcommerce.com/oauth2/token' => ['access_token' => 'bc-a', 'context' => 'stores/abc12'], '/v2/orders' => Http::response('', 204), '/v3/hooks' => ['data' => ['id' => 1]]];

        [, $q] = $this->start('flipkart');
        $a = $this->finish(['state' => $q['state'], 'code' => 'c'])->assertOk()->assertJsonPath('status', 'active')->json();
        $this->travel(61)->days();
        $this->post_("integrations/{$a['id']}/test")->assertJsonPath('succeeded', true);
        $this->assertStringContainsString('grant_type=refresh_token&refresh_token=fk-r', $this->last('oauth/token')->url());

        [, $q] = $this->start('wix');
        parse_str(parse_url($q['postInstallationUrl'], PHP_URL_QUERY), $s);
        $data = rtrim(strtr(base64_encode('{"instanceId":"site-1"}'), '+/', '-_'), '=');
        $this->finish(['state' => $s['state'], 'instanceId' => 'site-1', 'signedInstance' => rtrim(strtr(base64_encode(hash_hmac('sha256', $data, 'ws', true)), '+/', '-_'), '=').'.'.$data])->assertOk()->assertJsonPath('status', 'active');
        $this->assertSame(['wix-a'], $this->last('orders/search')->header('Authorization'));
        $this->assertSame([], $this->last('orders/search')->header('wix-site-id'));

        // Without an attempt of this person, an answer from BigCommerce is worth nothing.
        $answer = ['code' => 'c', 'context' => 'stores/abc12', 'scope' => 'store_v2_orders'];
        $this->finish($answer)->assertConflict();
        $this->start('bigcommerce');
        $this->finish($answer)->assertOk()->assertJsonPath('status', 'active')->assertJsonPath('label', 'BigCommerce abc12');
        $this->assertSame(['bc-a'], $this->last('/v2/orders')->header('X-Auth-Token'));
        $this->finish($answer)->assertConflict();
    }

    public function test_only_the_platform_administrator_sets_up_the_apps(): void
    {
        $this->company();
        $body = ['credentials' => ['client_id' => 'cid', 'client_secret' => 'very-secret']];
        $as = fn () => $this->actingAs(User::find($this->user->id))->withSession(['tenant_id' => $this->tenant]);
        $as()->getJson('/panel/platform/apps')->assertForbidden();
        $as()->putJson('/panel/platform/apps/shopify', $body)->assertForbidden();
        DB::connection('owner')->table('users')->where('id', $this->user->id)->update(['is_platform_admin' => true]);
        $as()->putJson('/panel/platform/apps/shopify', $body)->assertForbidden()->assertJsonPath('code', 'mfa_required');
        DB::table('user_mfa_methods')->insert(['user_id' => $this->user->id, 'type' => 'totp', 'secret_ciphertext' => '\\x00', 'confirmed_at' => now()]);
        $r = $as()->putJson('/panel/platform/apps/shopify', $body)->assertOk()->assertJsonPath('return_url', 'https://panel.example.com/connect/callback');
        $this->assertTrue(collect($r->json('data'))->firstWhere('code', 'shopify')['ready']);
        $this->assertStringNotContainsString('very-secret', $r->getContent().DB::table('platform_apps')->value('sealed'));
        $as()->putJson('/panel/platform/apps/amazon_shipping', ['credentials' => ['authorize_url' => 'https://evil.example/amazon.in/', 'client_id' => 'a', 'client_secret' => 'b', 'stage' => 'draft']])->assertStatus(422);
        $this->assertTrue($this->get_('connectors/shopify')->json('one_click.ready'));
        $this->artisan('auxoraship:rewrap')->assertOk();
        $this->assertSame('very-secret', PlatformApps::get('shopify')['client_secret']);
    }

    public function test_email_through_the_companys_own_server(): void
    {
        $this->company();
        // A server that refuses: nothing counts as connected.
        $c = ['host' => '127.0.0.1', 'port' => '2525', 'username' => 'u', 'password' => 'p', 'from' => 'orders@example.com'];
        $a = $this->post_('integrations', ['connector_code' => 'smtp', 'label' => 'Email', 'environment' => 'live', 'credentials' => $c])->assertCreated()->assertJsonPath('status', 'error')->json();
        $this->post_('integrations', ['connector_code' => 'smtp', 'label' => 'Email', 'environment' => 'live', 'credentials' => ['port' => '22'] + $c])->assertStatus(422);
        $this->inside(function () use ($a) {
            $x = IntegrationAccount::find($a['id']);
            $x->update(['status' => 'active']);
            $n = Notification::create(['channel' => 'email', 'purpose' => 'transactional', 'status' => 'queued', 'recipient' => 'b@example.com', 'title' => 'Hi', 'body' => 'Text']);
            try {
                (new SendEmail($n->id))->handle();
                $this->fail('An email that was not taken must not count as sent.');
            } catch (\RuntimeException) {
                $this->assertSame('queued', $n->refresh()->status);
            }
            $this->assertInstanceOf(Smtp::class, Registry::service($x));
        });
    }
}
