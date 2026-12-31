<?php

namespace Tests\Feature;

use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerJournal;
use App\Models\User;
use App\Modules\Platform\Totp;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    private function apiKey(array $scopes, string $env = 'live', array $client = []): string
    {
        $c = $this->post_('api-clients', $client + ['name' => 'ERP', 'environment' => $env])->assertCreated()->json('id');

        return $this->post_('api-keys', ['api_client_id' => $c, 'scopes' => $scopes])->assertCreated()->json('key');
    }

    public function test_every_list_opens_and_shows_nothing_of_another_company(): void
    {
        $this->company('Company One');
        $w = $this->warehouse();
        $sku = $this->sku('ONLY-ONE', 5, $w['id']);
        $this->addTestCourier();
        $o = $this->order([], ['name' => 'Private Person']);
        $s = $this->booked($o);
        $ids = [$w['id'], $sku['id'], $o['id'], $s['id']];
        $paths = collect(Route::getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'panel/v1/') && in_array('GET', $r->methods(), true) && ! str_contains($r->uri(), '{') && ! str_contains($r->uri(), 'files/photo') && ! str_contains($r->uri(), 'oauth/consent'))->map(fn ($r) => substr($r->uri(), 9))->unique()->values();
        $this->assertGreaterThan(50, count($paths));
        foreach ($paths as $p) {
            $this->get_($p)->assertOk();
        }
        $one = [$this->user, $this->tenant];
        $this->company('Company Two');
        foreach ($paths as $p) {
            $body = $this->get_($p)->assertOk()->getContent();
            foreach ([...$ids, 'ONLY-ONE', 'Private Person', $one[1]] as $x) {
                $this->assertStringNotContainsString($x, $body, $p);
            }
        }
        foreach (["orders/{$o['id']}", "shipments/{$s['id']}", "tracking/{$s['awb_numbers'][0]}", "shipments/{$s['id']}/documents"] as $p) {
            $this->get_($p)->assertNotFound();
        }
        $this->post_("orders/{$o['id']}/cancel")->assertNotFound();
        $this->post_("shipments/{$s['id']}/cancel")->assertNotFound();
        $this->post_('inventory/adjustments', ['sku_id' => $sku['id'], 'warehouse_id' => $w['id'], 'quantity' => 5, 'reason' => 'receipt'])->assertNotFound();
        // Changing the session to someone else's company gives nothing.
        $this->tenant = $one[1];
        $this->get_('orders')->assertForbidden();
        // Even plain SQL without a company sees no rows.
        Tenancy::set(null);
        foreach (['orders', 'shipments', 'integration_credentials', 'ledger_entries', 'audit_logs'] as $t) {
            $this->assertSame(0, DB::table($t)->count(), $t);
        }
    }

    public function test_roles_limit_what_people_can_do(): void
    {
        $this->company();
        $w = $this->warehouse();
        $w2 = $this->warehouse(['code' => 'W2', 'name' => 'Second']);
        $o = $this->order(['warehouse_id' => $w['id']]);
        $o2 = $this->order(['warehouse_id' => $w2['id']]);
        $owner = $this->user;
        $link = $this->post_('team/invites', ['email' => 'packer'.random_int(1, 1e9).'@example.com', 'role_code' => 'warehouse'])->assertCreated()->json('link');
        \Auth::logout();
        $this->postJson('/panel/invites/accept', ['token' => basename($link), 'full_name' => 'Packer', 'password' => 'packing-boxes-1'])->assertOk();
        $this->postJson('/panel/invites/accept', ['token' => basename($link), 'full_name' => 'Packer', 'password' => 'packing-boxes-1'])->assertNotFound();
        $packer = User::latest('created_at')->where('full_name', 'Packer')->first();
        $this->user = $packer;
        $this->get_('orders')->assertOk()->assertJsonCount(2, 'data');
        $this->get_('ledger-entries')->assertForbidden();
        $this->post_("orders/{$o['id']}/cancel")->assertForbidden();
        $this->get_('team')->assertForbidden();
        $this->post_('api-keys', [])->assertForbidden();
        $this->post_('reports', ['type' => 'ledger'])->assertForbidden();

        $this->user = $owner;
        $m = collect($this->get_('team')->json('data'))->firstWhere('user_id', $packer->id);
        $this->call_('PATCH', "team/{$m['id']}", ['warehouse_scope' => [$w['id']]])->assertOk();
        $me = collect($this->get_('team')->json('data'))->firstWhere('user_id', $owner->id);
        $viewer = collect($this->get_('roles')->json('data'))->firstWhere('code', 'viewer')['id'];
        $this->call_('PATCH', "team/{$me['id']}", ['role_id' => $viewer])->assertStatus(409);
        $this->user = $packer;
        $this->get_('orders')->assertJsonCount(1, 'data');
        $this->get_("orders/{$o2['id']}")->assertNotFound();
        $this->post_('scans', ['warehouse_id' => $w2['id'], 'stage' => 'pack', 'barcode' => 'x'])->assertForbidden();
    }

    public function test_api_keys(): void
    {
        $this->company();
        $this->warehouse();
        $this->addTestCourier();
        $read = $this->apiKey(['orders:read']);
        $write = $this->apiKey(['orders:read', 'orders:write', 'shipments:read', 'shipments:write']);
        $sandbox = $this->apiKey(['orders:read', 'orders:write', 'shipments:read', 'shipments:write', 'finance:read'], 'sandbox');
        $locked = $this->apiKey(['orders:read'], 'live', ['allowed_ips' => ['10.1.0.0/16']]);
        $this->getJson('/v1/orders')->assertUnauthorized();
        $this->key = $read.'x';
        $this->get_('orders')->assertUnauthorized();
        $this->key = $locked;
        $this->get_('orders')->assertForbidden();
        $this->key = $read;
        $this->get_('orders')->assertOk()->assertHeader('X-RateLimit-Limit', '120');
        $this->post_('orders', self::orderData())->assertForbidden();

        $this->key = $write;
        $d = self::orderData();
        $h = ['Idempotency-Key' => 'k-1'];
        $a = $this->call_('POST', 'orders', $d, $h)->assertCreated();
        $b = $this->call_('POST', 'orders', $d, $h)->assertCreated()->assertHeader('Idempotent-Replay', 'true');
        $this->assertSame($a->json('id'), $b->json('id'));
        $this->call_('POST', 'orders', ['order_number' => 'other'] + $d, $h)->assertStatus(422);
        $this->json('POST', '/v1/orders', $d, ['Authorization' => "Bearer $write"])->assertStatus(400);
        $this->post_('shipments', ['order_id' => $a->json('id')])->assertStatus(409);

        $this->key = $sandbox;
        $this->get_('orders')->assertJsonCount(0, 'data');
        $this->get_("orders/{$a->json('id')}")->assertNotFound();
        $o = $this->post_('orders', self::orderData())->assertCreated()->json();
        $this->post_('shipments', ['order_id' => $o['id']])->assertStatus(202)->assertJsonPath('is_test', true);
        $this->get_('ledger-entries')->assertForbidden();

        $this->key = null;
        $k = collect($this->get_('api-keys')->json('data'))->firstWhere('prefix', substr($read, 0, 20));
        $this->assertArrayNotHasKey('key', $k);
        $this->call_('DELETE', "api-keys/{$k['id']}")->assertNoContent();
        $this->key = $read;
        $this->get_('orders')->assertUnauthorized();
    }

    public function test_history_and_ledger_cannot_be_rewritten(): void
    {
        $this->company();
        $this->warehouse();
        $a = $this->addTestCourier();
        $w = $this->get_('wallets')->json('data.0.id');
        $this->post_("wallets/$w/transactions", ['type' => 'recharge', 'amount_minor' => 5000, 'reference' => 'R1'])->assertCreated();
        $this->post_("wallets/$w/transactions", ['type' => 'recharge', 'amount_minor' => 5000, 'reference' => 'R1'])->assertStatus(422);
        foreach (['ledger_entries' => ['amount_minor' => 1], 'ledger_journals' => ['memo' => 'x'], 'audit_logs' => ['action' => 'x'], 'provider_requests' => ['url' => 'x']] as $t => $set) {
            foreach (['update', 'delete'] as $do) {
                try {
                    $this->inside(fn () => $do === 'update' ? DB::table($t)->update($set) : DB::table($t)->delete());
                    $n = $this->inside(fn () => DB::table($t)->count());
                    $this->fail("$t allowed $do ($n rows)");
                } catch (QueryException $e) {
                    $this->assertNotEmpty($e->getMessage());
                }
            }
        }
        $this->expectException(\PDOException::class);
        $this->inside(fn () => DB::transaction(function () {
            $j = LedgerJournal::create(['posting_key' => 'one-sided', 'type' => 'adjustment', 'currency' => 'INR', 'occurred_at' => now(), 'source_type' => 'x']);
            LedgerEntry::create(['journal_id' => $j->id, 'account_id' => LedgerAccount::first()->id, 'currency' => 'INR', 'amount_minor' => 100]);
        }));
    }

    public function test_login_limits_mfa_and_suspension(): void
    {
        $this->company();
        $email = $this->user->email;
        $s = $this->post_('me/mfa/start')->assertOk()->json('secret');
        $code = fn () => Totp::code($s, intdiv(now()->timestamp, 30));
        $this->post_('me/mfa/confirm', ['code' => '000000'])->assertStatus(422);
        $rc = $this->post_('me/mfa/confirm', ['code' => $code()])->assertOk()->json('recovery_codes');
        $this->assertCount(8, $rc);
        \Auth::logout();
        $this->app['session']->flush();
        $this->postJson('/panel/login', ['email' => $email, 'password' => 'correct-horse-9'])->assertOk()->assertJsonPath('next', 'mfa');
        $this->assertGuest();
        for ($i = 0; $i < 8; $i++) {
            $this->travel(7)->seconds();
            $this->postJson('/panel/login', ['email' => $email, 'password' => 'wrong'])->assertUnauthorized();
        }
        $this->travel(61)->seconds();
        $this->postJson('/panel/login', ['email' => $email, 'password' => 'correct-horse-9'])->assertStatus(429);
        DB::select("select set_tenant_status(?, 'suspended')", [$this->tenant]);
        $this->get_('orders')->assertForbidden()->assertJsonPath('code', 'company_suspended');
        $this->getJson('/panel/platform/tenants')->assertForbidden();
    }

    public function test_addresses_inside_our_network_are_refused(): void
    {
        config(['auxoraship.allow_private_urls' => false]);
        $this->company();
        foreach (['https://localhost/x', 'https://127.0.0.1/x', 'https://169.254.169.254/latest', 'https://10.0.0.8/x', 'https://[::1]/x', 'http://example.com/x', 'https://user:pw@example.com/x', 'https://example.com:22/x'] as $u) {
            $this->post_('webhook-subscriptions', ['url' => $u, 'topics' => ['*']])->assertStatus(422);
        }
    }
}
