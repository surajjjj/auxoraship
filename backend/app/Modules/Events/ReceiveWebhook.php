<?php

namespace App\Modules\Events;

use App\Models\IntegrationAccount;
use App\Modules\Connectors\Registry;
use App\Modules\Connectors\Vault;
use App\Support\Problem;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/** Saves the message first and answers at once. The work happens in a queue. */
final class ReceiveWebhook
{
    /** Meta asks once whether this address is ours: it sends the secret as "verify token" and wants its challenge back. */
    public function hello(Request $r, string $token)
    {
        $row = DB::selectOne('select * from resolve_inbound_endpoint(?)', [$token]) ?? throw Problem::notFound('Webhook address');
        $ok = Tenancy::run($row->tenant_id, function () use ($r, $row) {
            $secret = (string) Vault::get(IntegrationAccount::findOrFail($row->account_id), 'webhook_secret');

            return $secret !== '' && $r->query('hub_mode') === 'subscribe' && hash_equals($secret, (string) $r->query('hub_verify_token'));
        });

        return $ok ? response((string) $r->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']) : throw new Problem(403, 'bad_signature', 'The verify token is wrong.');
    }

    public function __invoke(Request $r, string $token)
    {
        $row = DB::selectOne('select * from resolve_inbound_endpoint(?)', [$token]) ?? throw Problem::notFound('Webhook address');
        if (! RateLimiter::attempt('hook:'.$row->endpoint_id, 3000, fn () => true)) {
            throw new Problem(429, 'rate_limited', 'Too many calls.');
        }
        $body = $r->getContent();
        if (strlen($body) > 2_000_000) {
            throw new Problem(413, 'too_large', 'The body is larger than 2 MB.');
        }

        return Tenancy::run($row->tenant_id, function () use ($r, $row, $body) {
            $a = IntegrationAccount::findOrFail($row->account_id);
            $adapter = Registry::adapter($a);
            $headers = $r->headers->all();
            $secret = (string) Vault::get($a, 'webhook_secret');
            $valid = $secret !== '' && $adapter->verifyWebhook($headers, $body, $secret);
            if (! $valid && preg_match('/^webhook_id=\d+$/', $body)) {
                return response()->json(['ok' => true]); // WooCommerce says hello when a webhook is saved.
            }
            $json = json_decode($body, true);
            $provider = $a->kind === 'channel' && is_array($json) && $valid ? $adapter->parseWebhook($headers, $json) : [];
            $safe = array_intersect_key($headers, array_flip(['content-type', 'user-agent', 'x-shopify-topic', 'x-shopify-event-id', 'x-shopify-webhook-id', 'x-wc-webhook-topic', 'x-wc-webhook-delivery-id', 'x-event-id']));
            // Unsigned messages are kept as evidence, but only a few each hour, and never processed.
            if ($valid || RateLimiter::attempt('hook-bad:'.$row->endpoint_id, 20, fn () => true, 3600)) {
                $key = ($valid ? '' : 'bad:').($provider['event_id'] ?? null ?: hash('sha256', $body));
                $id = (string) Str::uuid7();
                $new = DB::table('inbound_events')->insertOrIgnore(['id' => $id, 'tenant_id' => $row->tenant_id, 'inbound_endpoint_id' => $row->endpoint_id, 'provider_event_id' => $provider['event_id'] ?? null, 'dedupe_key' => $key,
                    'topic' => $provider['topic'] ?? 'tracking', 'headers_redacted' => json_encode($safe), 'body' => '\\x'.bin2hex($body), 'signature_valid' => $valid, 'status' => $valid ? 'received' : 'ignored', 'last_error' => $valid ? null : 'The signature is wrong.']);
                if ($new && $valid) {
                    ProcessInbound::dispatch($id);
                }
            }
            if (! $valid) {
                throw new Problem(401, 'bad_signature', 'The signature is wrong.');
            }

            return response()->json(['ok' => true]);
        });
    }
}
