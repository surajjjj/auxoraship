<?php

namespace App\Modules\Events;

use App\Models\Order;
use App\Models\OutboxEvent;
use App\Models\Shipment;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use App\Modules\Automation\Engine;
use App\Modules\Automation\RunAutomation;
use App\Modules\Intelligence\Scorer;
use App\Modules\Notifications\Notifier;
use App\Modules\Orders\CodConfirm;
use App\Support\TenantJob;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\DB;

final class PublishEvents extends TenantJob implements ShouldBeUniqueUntilProcessing
{
    public int $uniqueFor = 60;

    public function __construct()
    {
        $this->forTenant('events');
    }

    public function uniqueId(): string
    {
        return $this->tenantId;
    }

    protected function work(): void
    {
        do {
            $ids = OutboxEvent::whereNull('published_at')->orderBy('created_at')->orderBy('id')->limit(100)->pluck('id');
            foreach ($ids as $id) {
                self::publish($id);
            }
        } while ($ids->count() === 100);
    }

    public static function publish(string $id): void
    {
        $runs = [];
        $deliveries = [];
        DB::transaction(function () use ($id, &$runs, &$deliveries) {
            $e = OutboxEvent::whereNull('published_at')->where('id', $id)->lock('for update skip locked')->first();
            if (! $e) {
                return;
            }
            foreach (WebhookSubscription::where('status', 'active')->get() as $s) {
                if (self::wants($s->topics, $e->event_type)) {
                    $deliveries[] = WebhookDelivery::create(['webhook_subscription_id' => $s->id, 'outbox_event_id' => $e->id, 'next_attempt_at' => now()])->id;
                }
            }
            // Scores come first, so that rules can use them.
            if ($e->event_type === 'order.created' && ($o = Order::find($e->aggregate_id))) {
                Scorer::order($o);
                CodConfirm::consider($o->refresh());
            } elseif ($e->event_type === 'order.updated' && ($o = Order::find($e->aggregate_id))) {
                CodConfirm::changed($o);
            } elseif ($e->event_type === 'shipment.booked' && ($s = Shipment::find($e->aggregate_id))) {
                Scorer::shipment($s);
            }
            $runs = Engine::match($e);
            Notifier::onEvent($e);
            $e->update(['published_at' => now()]);
        });
        foreach ($deliveries as $d) {
            DeliverWebhook::dispatch($d);
        }
        foreach ($runs as $r) {
            RunAutomation::dispatch($r);
        }
    }

    public static function wants(array $topics, string $type): bool
    {
        foreach ($topics as $t) {
            if ($t === '*' || $t === $type || (str_ends_with($t, '.*') && str_starts_with($type, substr($t, 0, -1)))) {
                return true;
            }
        }

        return false;
    }
}
