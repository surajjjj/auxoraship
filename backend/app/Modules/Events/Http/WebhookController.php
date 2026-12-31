<?php

namespace App\Modules\Events\Http;

use App\Models\OutboxEvent;
use App\Models\WebhookAttempt;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use App\Modules\Connectors\Vault;
use App\Modules\Events\DeliverWebhook;
use App\Modules\Events\Outbox;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Listing;
use App\Support\Problem;
use App\Support\SafeUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class WebhookController
{
    private static function sub(WebhookSubscription $s, ?string $secret = null): array
    {
        return $s->only('id', 'url', 'topics', 'status', 'consecutive_failures', 'created_at') + ($secret ? ['signing_secret' => $secret] : []);
    }

    public function index(Request $r)
    {
        return Listing::page($r, WebhookSubscription::query(), self::sub(...));
    }

    private static function data(Request $r): array
    {
        $d = $r->validate(['url' => 'required|string|max:1000', 'topics' => 'required|array|min:1|max:60', 'topics.*' => 'string|max:60']);
        SafeUrl::check($d['url']);
        foreach ($d['topics'] as $k => $t) {
            $all = $t === '*' || in_array($t, Outbox::TYPES, true) || (str_ends_with($t, '.*') && array_filter(Outbox::TYPES, fn ($x) => str_starts_with($x, substr($t, 0, -1))));
            if (! $all) {
                throw Problem::invalid("topics.$k", "There is no event called \"$t\".");
            }
        }

        return $d;
    }

    private static function secret(): string
    {
        return 'whsec_'.base64_encode(random_bytes(32));
    }

    public function store(Request $r)
    {
        $d = self::data($r);
        $a = Actor::current();
        $secret = self::secret();
        $s = new WebhookSubscription($d + ['api_client_id' => $a->type === 'api_client' ? $a->id : null, 'secret_ciphertext' => Vault::sealFor('webhook', $secret)]);
        $s->save();
        Audit::log('webhook.created', $s, null, $d);

        return response()->json(self::sub($s->refresh(), $secret), 201);
    }

    public function update(Request $r, string $id)
    {
        $s = WebhookSubscription::findOrFail($id);
        if ($r->has('url') || $r->has('topics')) {
            $s->fill(self::data($r));
        }
        if ($r->has('status')) {
            $s->fill($r->validate(['status' => 'in:active,paused']));
            $s->consecutive_failures = 0;
        }
        $before = $s->getOriginal();
        $s->save();
        Audit::log('webhook.updated', $s, array_intersect_key($before, array_flip(['url', 'status'])), $s->only('url', 'topics', 'status'));

        return response()->json(self::sub($s));
    }

    public function destroy(string $id)
    {
        $s = WebhookSubscription::findOrFail($id);
        Audit::log('webhook.deleted', $s, $s->only('url', 'topics'));
        // Old deliveries stay as history, so the address is switched off instead of erased.
        $s->update(['status' => 'disabled']);

        return response()->noContent();
    }

    public function rotate(string $id)
    {
        $s = WebhookSubscription::where('status', '!=', 'disabled')->findOrFail($id);
        $secret = self::secret();
        $s->update(['previous_secret_ciphertext' => $s->secret_ciphertext, 'previous_secret_expires_at' => now()->addDay(), 'secret_ciphertext' => Vault::sealFor('webhook', $secret)]);
        Audit::log('webhook.secret_rotated', $s);

        return response()->json(self::sub($s, $secret));
    }

    /** Sends a test message right now and says what the address answered. */
    public function test(string $id)
    {
        $s = WebhookSubscription::where('status', '!=', 'disabled')->findOrFail($id);
        $id = (string) Str::uuid7();
        $ts = (string) now()->getTimestamp();
        $body = json_encode(['id' => $id, 'type' => 'webhook.test', 'version' => 1, 'occurred_at' => now()->toIso8601ZuluString(), 'data' => ['message' => 'This is a test from Auxoraship.']]);
        SafeUrl::check($s->url);
        try {
            $x = Http::withOptions(['allow_redirects' => false, 'curl' => SafeUrl::curlOptions($s->url)])->connectTimeout(5)->timeout(10)
                ->withHeaders(['webhook-id' => $id, 'webhook-timestamp' => $ts, 'webhook-signature' => DeliverWebhook::signatures($s, "$id.$ts.$body")])->withBody($body, 'application/json')->post($s->url);

            return response()->json(['succeeded' => $x->successful(), 'checks' => [['name' => 'Answer', 'passed' => $x->successful(), 'message' => 'The address answered with HTTP '.$x->status().'.']]]);
        } catch (ConnectionException) {
            return response()->json(['succeeded' => false, 'checks' => [['name' => 'Answer', 'passed' => false, 'message' => 'The address did not answer.']]]);
        }
    }

    private static function delivery(WebhookDelivery $d, bool $full = false): array
    {
        $e = $d->outboxEvent;
        $last = WebhookAttempt::where('webhook_delivery_id', $d->id)->orderByDesc('attempt')->first();

        return $d->only('id', 'webhook_subscription_id', 'status', 'attempts', 'next_attempt_at', 'delivered_at', 'replay_of_id', 'created_at') + ['event_id' => $e->id, 'event_type' => $e->event_type, 'last_response_status' => $last?->response_status, 'last_error' => $last?->error]
            + ($full ? ['body' => Outbox::body($e), 'tries' => WebhookAttempt::where('webhook_delivery_id', $d->id)->orderBy('attempt')->get(['attempt', 'response_status', 'response_excerpt', 'duration_ms', 'error', 'created_at'])] : []);
    }

    public function deliveries(Request $r)
    {
        return Listing::page($r, Listing::filter($r, WebhookDelivery::with('outboxEvent'), ['subscription_id' => 'webhook_subscription_id', 'status']), self::delivery(...));
    }

    public function showDelivery(string $id)
    {
        return response()->json(self::delivery(WebhookDelivery::with('outboxEvent')->findOrFail($id), true));
    }

    public function replay(string $id)
    {
        $d = WebhookDelivery::findOrFail($id);
        if (WebhookSubscription::findOrFail($d->webhook_subscription_id)->status !== 'active') {
            throw Problem::conflict('webhook_off', 'Turn the webhook on first.');
        }
        $n = WebhookDelivery::create(['webhook_subscription_id' => $d->webhook_subscription_id, 'outbox_event_id' => $d->outbox_event_id, 'replay_of_id' => $d->id]);
        DeliverWebhook::dispatch($n->id);

        return response()->json(self::delivery($n->refresh()), 202);
    }

    public function events()
    {
        return response()->json(['data' => Outbox::TYPES]);
    }

    /** The newest events, for people who build against the API. */
    public function log(Request $r)
    {
        return Listing::page($r, Listing::filter($r, OutboxEvent::query(), ['event_type', 'aggregate_id']), fn ($e) => Outbox::body($e) + ['created_at' => $e->created_at]);
    }
}
