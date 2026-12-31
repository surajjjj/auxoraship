<?php

namespace App\Modules\Notifications;

use App\Models\Notification;
use App\Models\Tenant;
use App\Modules\Connectors\Registry;
use App\Support\Tenancy;
use App\Support\TenantJob;
use Illuminate\Support\Facades\Mail;

final class SendEmail extends TenantJob
{
    public function __construct(public string $notificationId)
    {
        $this->forTenant('default');
    }

    protected function work(): void
    {
        $n = Notification::findOrFail($this->notificationId);
        if ($n->status !== 'queued') {
            return;
        }
        // With its own mail server connected, a company never falls back to ours: the buyer would see another sender.
        if ($a = Notifier::account('email')) {
            $r = Registry::safely($a, fn () => Registry::service($a)->mail($n->recipient, $n->title, $n->body, Tenant::find(Tenancy::require())->name));
            if (! $r->isOk()) {
                throw new \RuntimeException((string) $r->message);
            }
            $n->update(['status' => 'sent', 'provider_message_id' => $r->data['message_id'] ?? null]);

            return;
        }
        Mail::raw($n->body, fn ($m) => $m->to($n->recipient)->subject($n->title));
        $n->update(['status' => 'sent']);
    }

    public function failed(\Throwable $e): void
    {
        Tenancy::run($this->tenantId, fn () => Notification::where('id', $this->notificationId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)]));
    }
}
