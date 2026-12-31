<?php

namespace App\Modules\Events;

use App\Models\Awb;
use App\Models\InboundEndpoint;
use App\Models\InboundEvent;
use App\Models\IntegrationAccount;
use App\Modules\Connectors\Registry;
use App\Modules\Notifications\Notifier;
use App\Modules\Orders\ChannelSync;
use App\Modules\Tracking\Tracker;
use App\Support\TenantJob;

final class ProcessInbound extends TenantJob
{
    private const WAIT = [60, 300, 1800, 7200, 21600];

    public int $tries = 1;

    public function __construct(public string $eventId)
    {
        $this->forTenant('events');
    }

    protected function work(): void
    {
        $claimed = InboundEvent::where('id', $this->eventId)->whereIn('status', ['received', 'failed', 'processing'])->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->update(['status' => 'processing', 'next_attempt_at' => now()->addMinutes(5)]);
        if (! $claimed) {
            return;
        }
        $e = InboundEvent::findOrFail($this->eventId);
        try {
            $done = $this->process($e);
            $e->update(['status' => $done ? 'processed' : 'ignored', 'processed_at' => now(), 'next_attempt_at' => null, 'last_error' => null, 'attempts' => $e->attempts + 1]);
        } catch (\Throwable $x) {
            $n = $e->attempts + 1;
            $wait = self::WAIT[$n - 1] ?? null;
            $e->update(['status' => $wait ? 'failed' : 'dead', 'attempts' => $n, 'next_attempt_at' => $wait ? now()->addSeconds($wait) : null, 'last_error' => mb_substr($x->getMessage(), 0, 500)]);
            report($x);
        }
    }

    private function process(InboundEvent $e): bool
    {
        $a = IntegrationAccount::findOrFail(InboundEndpoint::findOrFail($e->inbound_endpoint_id)->integration_account_id);
        $body = json_decode($e->body, true);
        if (! is_array($body) || $a->status === 'revoked') {
            return false;
        }
        if ($a->kind === 'channel') {
            $w = Registry::channel($a)->parseWebhook($e->headers_redacted ?? [], $body);

            return ChannelSync::fromWebhook($a, $w);
        }
        if ($a->kind === 'service') {
            return Notifier::delivered(Registry::service($a)->messageUpdates($body)) > 0;
        }
        $any = false;
        foreach (Registry::courier($a)->parseWebhook($body) as $awb => $events) {
            $row = Awb::where('integration_account_id', $a->id)->where('awb_number', (string) $awb)->first();
            if (! $row) {
                continue;
            }
            $any = true;
            $events === null ? Tracker::refresh($row) : Tracker::record($row, $events, 'webhook', $e->id);
        }

        return $any;
    }
}
