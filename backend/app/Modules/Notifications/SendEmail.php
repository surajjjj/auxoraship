<?php

namespace App\Modules\Notifications;

use App\Models\Notification;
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
        Mail::raw($n->body, fn ($m) => $m->to($n->recipient)->subject($n->title));
        $n->update(['status' => 'sent']);
    }

    public function failed(\Throwable $e): void
    {
        Tenancy::run($this->tenantId, fn () => Notification::where('id', $this->notificationId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)]));
    }
}
