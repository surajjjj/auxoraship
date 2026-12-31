<?php

namespace App\Modules\Events;

use App\Models\OutboxEvent;
use App\Models\WebhookAttempt;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use App\Modules\Connectors\Vault;
use App\Support\Problem;
use App\Support\SafeUrl;
use App\Support\TenantJob;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Sends one event to one customer URL. Tries 8 times over about 27 hours, then waits for a manual replay. */
final class DeliverWebhook extends TenantJob
{
    public const WAIT = [30, 120, 600, 3600, 10800, 28800, 54000];

    public int $tries = 1;

    public function __construct(public string $deliveryId)
    {
        $this->forTenant('webhooks');
    }

    protected function work(): void
    {
        $claimed = WebhookDelivery::where('id', $this->deliveryId)->whereIn('status', ['pending', 'retrying', 'delivering'])->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->update(['status' => 'delivering', 'next_attempt_at' => now()->addMinutes(3)]);
        if (! $claimed) {
            return;
        }
        $d = WebhookDelivery::findOrFail($this->deliveryId);
        $s = WebhookSubscription::findOrFail($d->webhook_subscription_id);
        $e = OutboxEvent::findOrFail($d->outbox_event_id);
        if ($s->status === 'disabled') {
            $d->update(['status' => 'dead', 'next_attempt_at' => null]);

            return;
        }
        $body = json_encode(Outbox::body($e), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ts = (string) now()->getTimestamp();
        $n = $d->attempts + 1;
        $t = hrtime(true);
        $status = null;
        $text = null;
        $error = null;
        try {
            SafeUrl::check($s->url);
            $r = Http::withOptions(['allow_redirects' => false, 'curl' => SafeUrl::curlOptions($s->url)])->connectTimeout(5)->timeout(15)
                ->withHeaders(['webhook-id' => $e->id, 'webhook-timestamp' => $ts, 'webhook-signature' => self::signatures($s, "$e->id.$ts.$body"), 'User-Agent' => 'Auxoraship-Webhooks/1.0'])->withBody($body, 'application/json')->post($s->url);
            $status = $r->status();
            $text = mb_substr(mb_scrub($r->body()), 0, 500);
        } catch (ConnectionException) {
            $error = 'The URL did not answer in time.';
        } catch (Problem $x) {
            $error = $x->getMessage();
        }
        WebhookAttempt::create(['webhook_delivery_id' => $d->id, 'attempt' => $n, 'response_status' => $status, 'response_excerpt' => $text, 'duration_ms' => (int) ((hrtime(true) - $t) / 1e6), 'error' => $error]);
        if ($status >= 200 && $status < 300) {
            $d->update(['status' => 'delivered', 'attempts' => $n, 'delivered_at' => now(), 'next_attempt_at' => null]);
            $s->update(['consecutive_failures' => 0]);

            return;
        }
        $wait = self::WAIT[$n - 1] ?? null;
        $d->update(['status' => $wait ? 'retrying' : 'dead', 'attempts' => $n, 'next_attempt_at' => $wait ? now()->addSeconds($wait + random_int(0, (int) ($wait / 10))) : null]);
        $s->increment('consecutive_failures');
        if ($s->consecutive_failures >= 100 && $s->status === 'active') {
            $s->update(['status' => 'paused']);
        }
    }

    /** During a secret change the message carries a signature for the old and the new secret. */
    public static function signatures(WebhookSubscription $s, string $signed): string
    {
        $out = [];
        $secrets = [$s->secret_ciphertext];
        if ($s->previous_secret_ciphertext && $s->previous_secret_expires_at?->isFuture()) {
            $secrets[] = $s->previous_secret_ciphertext;
        }
        foreach ($secrets as $c) {
            $key = base64_decode(substr(Vault::openFor('webhook', $c), 6));
            $out[] = 'v1,'.base64_encode(hash_hmac('sha256', $signed, $key, true));
        }

        return implode(' ', $out);
    }
}
