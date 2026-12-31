<?php

namespace App\Modules\Shipments;

use App\Models\BulkJob;
use App\Models\Order;
use App\Models\Shipment;
use App\Modules\Orders\OrderService;
use App\Support\Actor;
use App\Support\Problem;
use App\Support\Scope;
use App\Support\TenantJob;

final class BulkAction extends TenantJob
{
    public int $tries = 1;

    public int $timeout = 1800;

    /** @param list<string> $ids */
    public function __construct(public string $jobId, public array $ids, public array $options, public Actor $actor)
    {
        $this->forTenant('booking');
    }

    protected function work(): void
    {
        Actor::become($this->actor);
        $j = BulkJob::findOrFail($this->jobId);
        if ($j->status !== 'queued') {
            return;
        }
        $j->update(['status' => 'running']);
        $out = [];
        $docs = [];
        foreach ($this->ids as $n => $id) {
            $row = ['reference' => $id, 'status' => 'failed', 'shipment_id' => null, 'error' => null];
            try {
                if ($j->type === 'book') {
                    $s = Scope::shipments()->find($id);
                    $o = $s ? null : (Scope::orders()->find($id) ?? throw Problem::notFound('Order'));
                    $row['reference'] = $s?->number ?? $o->order_number;
                    $made = false;
                    if (! $s) {
                        $s = Shipment::where('order_id', $o->id)->whereIn('status', ['draft', 'booking_failed'])->where('direction', 'forward')->first();
                        $made = ! $s;
                        $s ??= ShipmentService::create($o, []);
                    }
                    try {
                        $s = BookingService::start($s);
                    } catch (Problem $e) {
                        if ($made) {
                            ShipmentService::dropDraft($s);
                            OrderService::settle(Order::findOrFail($o->id));
                        }
                        throw $e;
                    }
                    $row = ['shipment_id' => $s->id, 'status' => $s->status] + $row;
                } else {
                    $s = Scope::shipments()->findOrFail($id);
                    $row = ['reference' => $s->number, 'shipment_id' => $s->id] + $row;
                    $docs[] = Documents::label($s);
                    $row['status'] = 'ok';
                }
            } catch (Problem $e) {
                $row['error'] = $e->getMessage();
            } catch (\Throwable $e) {
                report($e);
                $row['error'] = 'An error on our side stopped this one.';
            }
            $out[] = $row;
            if ($n % 10 === 9) {
                $j->update(['results' => $out, 'succeeded' => count(array_filter($out, fn ($r) => ! $r['error'])), 'failed' => count(array_filter($out, fn ($r) => $r['error']))]);
            }
        }
        if ($docs) {
            $file = Documents::store('label', Documents::join($docs, $this->options['size'] ?? 'A6'), 'application/pdf', null, 'auxoraship', $this->options['size'] ?? 'A6');
            $out[] = ['reference' => 'All labels', 'status' => 'ok', 'shipment_id' => null, 'error' => null, 'document_id' => $file->id];
        }
        $bad = count(array_filter($out, fn ($r) => $r['error']));
        $j->update(['status' => 'completed', 'results' => $out, 'failed' => $bad, 'succeeded' => $j->total - $bad, 'finished_at' => now()]);
    }
}
