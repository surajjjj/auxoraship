<?php

namespace App\Modules\Notifications;

use App\Models\Notification;
use App\Models\NotificationTemplate;
use App\Modules\Connectors\Registry;
use App\Support\Tenancy;
use App\Support\TenantJob;

/** One SMS or WhatsApp message. It is never sent twice: without a clear answer it is marked as failed. */
final class SendText extends TenantJob
{
    public int $tries = 1;

    public function __construct(public string $notificationId)
    {
        $this->forTenant('default');
    }

    protected function work(): void
    {
        $n = Notification::where('status', 'queued')->find($this->notificationId);
        $a = $n ? Notifier::account($n->channel) : null;
        if (! $a) {
            $n?->update(['status' => 'suppressed', 'error' => 'The message service is not connected any more.']);

            return;
        }
        $t = NotificationTemplate::findOrFail($n->template_id);
        $r = Registry::safely($a, fn () => Registry::service($a)->send(['to' => $n->recipient, 'template' => $t->provider_template_id, 'language' => $t->language, 'params' => $n->data ?? []]));
        $n->update($r->isOk() ? ['status' => 'sent', 'provider_message_id' => $r->data['message_id'] ?? null] : ['status' => 'failed', 'error' => mb_substr((string) $r->message, 0, 300)]);
    }

    public function failed(\Throwable $e): void
    {
        Tenancy::run($this->tenantId, fn () => Notification::where('id', $this->notificationId)->where('status', 'queued')->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)]));
    }
}
