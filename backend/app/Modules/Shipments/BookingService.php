<?php

namespace App\Modules\Shipments;

use App\Models\Awb;
use App\Models\BookingAttempt;
use App\Models\CourierService;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Package;
use App\Models\RateQuote;
use App\Models\RateRequest;
use App\Models\SalesChannel;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\Warehouse;
use App\Models\WarehouseProviderLocation;
use App\Modules\Connectors\Accounts;
use App\Modules\Connectors\Registry;
use App\Modules\Connectors\Result;
use App\Modules\Events\Outbox;
use App\Modules\Finance\Freight;
use App\Modules\Finance\Invoicing;
use App\Modules\Orders\OrderService;
use App\Modules\Orders\PushTracking;
use App\Modules\Prepaid\Prepaid;
use App\Modules\Rates\Allocator;
use App\Modules\Rates\RateEngine;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Problem;
use App\Support\Settings;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * A shipment is "booked" only when the courier has answered with an AWB number.
 * If the answer is unclear the shipment waits as "booking_unknown" and can never be booked a second time by accident.
 */
final class BookingService
{
    public static function rateQuery(Shipment $s): array
    {
        $from = Warehouse::findOrFail($s->warehouse_id)->postal_code;
        $a = $s->order->orderAddresses()->where('type', 'shipping')->first();
        $to = (string) $a?->postal_code;
        $reverse = $s->direction === 'reverse';

        return ['from' => $reverse ? $to : $from, 'to' => $reverse ? $from : $to, 'packages' => $s->packages()->orderBy('sequence')->get(['weight_g', 'length_mm', 'width_mm', 'height_mm'])->toArray(), 'payment_method' => $s->payment_method, 'cod_minor' => $s->cod_amount_minor,
            'value_minor' => $s->declared_value_minor, 'currency' => $s->currency, 'direction' => $reverse ? 'reverse' : 'forward', 'to_country' => $a?->country ?? 'IN', 'order_id' => $s->order_id];
    }

    public static function compare(Shipment $s): RateRequest
    {
        return RateEngine::compare(self::rateQuery($s), fn (CourierService $svc) => self::payload($s, $svc, $s->number, null));
    }

    /** Chooses the courier now, books in the background. */
    public static function start(Shipment $s, ?string $quoteId = null, ?string $serviceId = null, ?string $reason = null): Shipment
    {
        if (! in_array($s->status, ['draft', 'booking_failed'], true)) {
            throw Problem::conflict('cannot_book', $s->status === 'booking_unknown' ? 'The courier may already have this booking. Resolve it first, so the parcel is not booked twice.' : 'This shipment is already booked or closed.');
        }
        $quote = null;
        if ($quoteId) {
            $quote = RateQuote::findOrFail($quoteId);
            $req = RateRequest::findOrFail($quote->rate_request_id);
            if ($quote->status !== 'quoted') {
                throw Problem::invalid('rate_quote_id', 'This courier did not give a price for the shipment.');
            }
            $weight = (int) $s->packages()->sum('weight_g');
            if ($quote->expires_at?->isPast() || $req->order_id !== $s->order_id || $req->actual_weight_g !== $weight || $req->cod_amount_minor !== $s->cod_amount_minor) {
                $serviceId = $quote->courier_service_id; // The old price no longer fits: take a new one for the same service.
                $quote = null;
            }
        }
        if (! $quote) {
            $req = self::compare($s);
            if ($serviceId) {
                $quote = RateQuote::where('rate_request_id', $req->id)->where('courier_service_id', $serviceId)->where('status', 'quoted')->orderBy('source')->first();
                if (! $quote) {
                    $why = RateQuote::where('rate_request_id', $req->id)->where('courier_service_id', $serviceId)->value('error');
                    throw Problem::conflict('no_price', 'This courier cannot carry the shipment: '.($why ?? 'it does not serve this route.'));
                }
            }
        }
        $quote = Allocator::decide($req, $s->order, $quote, $reason);

        return self::begin($s, $quote);
    }

    private static function begin(Shipment $s, RateQuote $quote): Shipment
    {
        $svc = CourierService::findOrFail($quote->courier_service_id);
        $account = $svc->integrationAccount;
        $order = Order::findOrFail($s->order_id);
        $sandbox = $account->environment === 'sandbox';
        $actor = Actor::current();
        if ($account->status !== 'active' || ! $svc->is_enabled) {
            throw Problem::conflict('courier_off', "{$account->label} is not active. Check it in Settings, under API and connections.");
        }
        if ($sandbox && SalesChannel::where('id', $order->sales_channel_id)->value('type') === 'connected') {
            throw Problem::conflict('test_courier_real_order', 'This is a real order from your store. A test courier moves no parcel, so it cannot be used here.');
        }
        if ($actor->type === 'api_client' && ($actor->environment === 'sandbox') !== $sandbox) {
            throw Problem::conflict('wrong_environment', $sandbox ? 'A live API key cannot book with a test account.' : 'A sandbox API key can book only with a test account.');
        }
        if ($svc->mode === 'international') {
            Customs::check($s);
        }
        $location = WarehouseProviderLocation::where('warehouse_id', $s->warehouse_id)->where('integration_account_id', $account->id)->first();
        if (Registry::classOf($account)::needsWarehouse() && $location?->status !== 'verified') {
            $w = Accounts::registerWarehouse($account, Warehouse::findOrFail($s->warehouse_id));
            if (! $w->isOk()) {
                throw Problem::conflict('warehouse_not_registered', "The warehouse is not registered with {$account->label}: {$w->message}");
            }
        }

        $attempt = DB::transaction(function () use ($s, $quote, $svc, $sandbox) {
            $s = Shipment::where('id', $s->id)->lockForUpdate()->firstOrFail();
            if (! in_array($s->status, ['draft', 'booking_failed'], true) || BookingAttempt::where('shipment_id', $s->id)->whereIn('status', ['sent', 'confirmed', 'unknown'])->exists()) {
                throw Problem::conflict('already_booking', 'This shipment is already being booked.');
            }
            $n = (int) BookingAttempt::where('shipment_id', $s->id)->max('attempt') + 1;
            $s->update(['status' => 'booking', 'courier_service_id' => $svc->id, 'rate_quote_id' => $quote->id, 'is_test' => $sandbox, 'chargeable_weight_g' => $quote->chargeable_weight_g]);

            $a = BookingAttempt::create(['shipment_id' => $s->id, 'attempt' => $n, 'status' => 'sent', 'idempotency_key' => $n === 1 ? $s->number : "{$s->number}-R$n"]);
            Prepaid::reserve($s, $a, $quote);

            return $a;
        });
        BookShipment::dispatch($attempt->id);

        return $s->refresh();
    }

    /** Called once for each attempt. The row lock keeps two workers from sending the same booking. */
    public static function send(BookingAttempt $a): void
    {
        $claimed = BookingAttempt::where('id', $a->id)->where('status', 'sent')->whereNull('provider_reference')->update(['provider_reference' => 'sending']);
        if (! $claimed) {
            return;
        }
        $s = Shipment::findOrFail($a->shipment_id);
        $svc = CourierService::findOrFail($s->courier_service_id);
        $account = $svc->integrationAccount;
        $reached = false;
        try {
            $payload = self::payload($s, $svc, $a->idempotency_key, $s->rateQuote?->source === 'provider_api' ? $s->rateQuote->total_minor : null);
            $adapter = Registry::courier($account);
            $reached = true;
            $r = Registry::safely($account, fn () => $s->direction === 'reverse' ? $adapter->bookReturn($payload) : $adapter->book($payload));
        } catch (\Throwable $e) {
            report($e);
            $r = $reached ? Result::unknown('The booking stopped in the middle: '.$e->getMessage()) : Result::refused('not_sent', 'The booking could not be prepared: '.$e->getMessage());
        }
        self::finish($a, $r);
    }

    public static function finish(BookingAttempt $a, Result $r): void
    {
        DB::transaction(function () use ($a, $r) {
            $s = Shipment::where('id', $a->shipment_id)->lockForUpdate()->firstOrFail();
            $a->refresh();
            if (in_array($a->status, ['confirmed', 'rejected', 'resolved_not_booked'], true)) {
                return;
            }
            $awbs = array_values(array_filter($r->data['awbs'] ?? []));
            if ($r->isOk() && $awbs && $r->requestId) {
                self::confirm($s, $a, $r, $awbs);

                return;
            }
            if ($r->isOk() || $r->status === 'unknown') {
                $a->update(['status' => 'unknown', 'provider_request_id' => $r->requestId ?? $a->provider_request_id, 'error_code' => 'no_clear_answer', 'error_message' => $r->message ?? 'The courier sent no AWB number.']);
                if ($s->status !== 'booking_unknown') {
                    $s->update(['status' => 'booking_unknown']);
                    ShipmentService::exception($s, 'booking_unknown', $a->error_message);
                    Outbox::emit('shipment.booking_unknown', $s, ShipmentView::event($s) + ['error' => $a->error_message]);
                    ResolveBooking::dispatch($a->id)->delay(60);
                }

                return;
            }
            $a->update(['status' => 'rejected', 'provider_request_id' => $r->requestId, 'error_code' => $r->code, 'error_message' => $r->message, 'resolved_at' => now()]);
            $s->update(['status' => 'booking_failed']);
            Prepaid::release($a);
            Outbox::emit('shipment.booking_failed', $s, ShipmentView::event($s) + ['error' => $r->message]);
        });
    }

    private static function confirm(Shipment $s, BookingAttempt $a, Result $r, array $awbs): void
    {
        $account = CourierService::findOrFail($s->courier_service_id)->integration_account_id;
        $boxes = Package::where('shipment_id', $s->id)->orderBy('sequence')->get();
        foreach ($awbs as $i => $n) {
            Awb::create(['shipment_id' => $s->id, 'package_id' => $boxes[$i]->id ?? null, 'integration_account_id' => $account, 'awb_number' => (string) $n, 'is_primary' => $i === 0, 'source' => 'booking_response', 'provider_request_id' => $r->requestId]);
        }
        $a->update(['status' => 'confirmed', 'provider_reference' => $r->data['provider_ref'] ?? $awbs[0], 'provider_request_id' => $r->requestId, 'resolved_at' => now(), 'error_code' => null, 'error_message' => null]);
        $s->update(['status' => 'booked', 'provider_confirmed_at' => now(), 'provider_shipment_id' => $r->data['provider_ref'] ?? null, 'chargeable_weight_g' => $r->data['chargeable_g'] ?? $s->chargeable_weight_g,
            'promised_delivery_on' => $r->data['promised_on'] ?? ($s->rateQuote?->eta_days ? now()->addDays($s->rateQuote->eta_days)->toDateString() : null)]);
        ShipmentService::countFulfilled($s, 1);
        ShipmentService::resolveExceptions($s, ['booking_unknown']);
        Freight::estimate($s);
        Prepaid::charge($s, $a);
        if (! empty($r->data['label'])) {
            Documents::store('label', $r->data['label']['content'], $r->data['label']['mime'], $s, 'provider');
        }
        if ($s->direction === 'forward' && ! $s->is_test && Tenant::find(Tenancy::require())->gstin) {
            Invoicing::forOrder($s->order);
        }
        Outbox::emit('shipment.booked', $s, ShipmentView::event($s) + ['promised_delivery_on' => $s->promised_delivery_on?->toDateString()]);
        MakeLabel::dispatch($s->id);
        if (! $s->is_test && $s->direction === 'forward' && Settings::get('sync_to_channel')) {
            PushTracking::dispatch($s->id);
        }
    }

    /** Asks the courier what happened. */
    public static function resolve(BookingAttempt $a): Result
    {
        $s = Shipment::findOrFail($a->shipment_id);
        $svc = CourierService::findOrFail($s->courier_service_id);
        $payload = self::payload($s, $svc, $a->idempotency_key, null);
        $r = Registry::safely($svc->integrationAccount, fn () => Registry::courier($svc->integrationAccount)->resolve($payload, $a->created_at));
        if ($r->isOk()) {
            self::finish($a, $r);
        } elseif ($r->code === 'not_booked') {
            self::notBooked($a, 'The courier confirmed that nothing was booked.', $r->requestId);
        } else {
            $a->update(['error_message' => $r->message]);
        }

        return $r;
    }

    public static function notBooked(BookingAttempt $a, string $why, ?string $requestId = null): void
    {
        DB::transaction(function () use ($a, $why, $requestId) {
            $s = Shipment::where('id', $a->shipment_id)->lockForUpdate()->firstOrFail();
            if ($s->status !== 'booking_unknown') {
                throw Problem::conflict('already_resolved', 'This booking is already resolved.');
            }
            $a->update(['status' => 'resolved_not_booked', 'resolved_at' => now(), 'error_message' => $why, 'provider_request_id' => $requestId ?? $a->provider_request_id]);
            $s->update(['status' => 'booking_failed']);
            Prepaid::release($a);
            ShipmentService::resolveExceptions($s, ['booking_unknown']);
        });
    }

    /** A person found the AWB in the courier panel. It is accepted only if the courier's tracking knows it. */
    public static function attachAwb(Shipment $s, array $awbs): void
    {
        $a = BookingAttempt::where('shipment_id', $s->id)->where('status', 'unknown')->firstOrFail();
        $account = CourierService::findOrFail($s->courier_service_id)->integrationAccount;
        if (count($awbs) !== $s->packages()->count()) {
            throw Problem::invalid('awb_numbers', 'Give one AWB number for each box.');
        }
        $request = null;
        foreach ($awbs as $n) {
            $r = Registry::safely($account, fn () => Registry::courier($account)->track($n));
            if (! $r->isOk() || ! $r->requestId) {
                throw Problem::invalid('awb_numbers', "{$account->label} does not know the number $n: {$r->message}", 'not_confirmed');
            }
            $request = $r->requestId;
        }
        self::finish($a, Result::ok(['awbs' => $awbs], $request));
        Audit::log('shipment.booking_resolved', $s, null, ['awb_numbers' => $awbs]);
    }

    public static function cancel(Shipment $s): Shipment
    {
        if (in_array($s->status, ['draft', 'booking_failed'], true)) {
            DB::transaction(function () use ($s) {
                ShipmentService::dropDraft($s);
                OrderService::settle($s->order);
            });

            return $s;
        }
        if (! in_array($s->status, ['booked', 'pickup_scheduled'], true)) {
            throw Problem::conflict('cannot_cancel', match ($s->status) {
                'booking', 'booking_unknown' => 'The courier has not confirmed this booking yet. Resolve it first.',
                'cancelled', 'cancel_requested' => 'This shipment is already cancelled or being cancelled.',
                default => 'The courier already has the parcel. Ask for a return to origin instead.',
            });
        }
        $was = $s->status;
        $s->update(['status' => 'cancel_requested']);
        Audit::log('shipment.cancel_requested', $s, ['status' => $was], ['status' => 'cancel_requested']);
        CancelShipment::dispatch($s->id, $was);

        return $s->refresh();
    }

    public static function cancelNow(Shipment $s, string $was): void
    {
        if ($s->status !== 'cancel_requested') {
            return;
        }
        $account = CourierService::findOrFail($s->courier_service_id)->integrationAccount;
        $awbs = Awb::where('shipment_id', $s->id)->where('status', 'assigned')->orderByDesc('is_primary')->get();
        foreach ($awbs as $awb) {
            $r = Registry::safely($account, fn () => Registry::courier($account)->cancel($awb->awb_number, $s->provider_shipment_id, $s->direction === 'reverse'));
            if (! $r->isOk()) {
                DB::transaction(function () use ($s, $was, $r) {
                    $s->update(['status' => $was]);
                    ShipmentService::exception($s, 'other', 'The courier did not confirm the cancellation: '.$r->message);
                    Outbox::emit('shipment.cancel_failed', $s, ShipmentView::event($s) + ['error' => $r->message]);
                });

                return;
            }
            $awb->update(['status' => 'cancelled']);
        }
        DB::transaction(fn () => self::markCancelled($s));
    }

    public static function markCancelled(Shipment $s): void
    {
        $left = Package::where('shipment_id', $s->id)->whereNotNull('dispatched_at')->exists();
        $s->update(['status' => 'cancelled']);
        ShipmentService::countFulfilled($s, -1);
        Freight::cancelEstimate($s);
        Prepaid::cancelled($s);
        if ($left) {
            ShipmentService::exception($s, 'other', 'Cancelled after it left the warehouse. Check that the parcel came back and correct the stock.');
        }
        Outbox::emit('shipment.cancelled', $s, ShipmentView::event($s));
    }

    /** Builds the shipment in the shape that all adapters read. */
    public static function payload(Shipment $s, CourierService $svc, string $reference, ?int $quoted): array
    {
        $o = $s->order()->with('orderAddresses', 'customer')->first();
        $w = Warehouse::findOrFail($s->warehouse_id);
        $t = Tenant::findOrFail(Tenancy::require());
        $a = $o->orderAddresses->firstWhere('type', 'shipping');
        $loc = WarehouseProviderLocation::where('warehouse_id', $w->id)->where('integration_account_id', $svc->integration_account_id)->value('provider_location_id');
        $house = Accounts::warehouse($w) + ['location_id' => $loc ?? $w->name];
        $house['email'] = Settings::get('brand.support_email');
        $buyer = ['name' => $a->name, 'phone' => $a->phone_e164, 'email' => $o->customer?->email, 'line1' => $a->line1, 'line2' => trim(($a->line2 ?? '').' '.($a->landmark ?? '')) ?: null, 'city' => (string) $a->city, 'state' => (string) $a->state, 'postal_code' => (string) $a->postal_code, 'country' => $a->country, 'location_id' => null];
        $invoice = Invoice::where('order_id', $o->id)->where('type', 'tax_invoice')->where('status', 'issued')->first();
        $items = $s->shipmentItems()->with('orderItem.sku.product')->get()->groupBy('order_item_id')->map(function ($g) {
            $i = $g[0]->orderItem;
            $n = (int) $g->sum('quantity');

            return ['name' => $i->name, 'sku' => $i->sku?->code ?? $i->external_item_id, 'quantity' => $n, 'price_minor' => intdiv($i->total_minor, $i->quantity), 'tax_minor' => intdiv($i->tax_minor * $n, $i->quantity), 'hsn' => $i->hsn_code, 'weight_g' => $i->sku?->weight_g,
                'origin_country' => $i->sku?->product?->origin_country ?? 'IN', 'customs_description' => $i->sku?->product?->customs_description ?? $i->name];
        })->values()->all();
        $reverse = $s->direction === 'reverse';

        return ['reference' => $reference, 'service_code' => $svc->provider_service_code, 'payment_method' => $s->payment_method, 'cod_minor' => $s->cod_amount_minor, 'value_minor' => $s->declared_value_minor, 'tax_minor' => array_sum(array_column($items, 'tax_minor')), 'currency' => $s->currency,
            'invoice_number' => $invoice?->number ?? $o->order_number, 'invoice_date' => ($invoice?->issued_on ?? $o->placed_at)->toDateString(), 'eway_bill' => $s->eway_bill_number, 'gstin' => $w->gstin ?? $t->gstin, 'from' => $reverse ? $buyer : $house, 'to' => $reverse ? $house : $buyer, 'return_to' => $house,
            'packages' => $s->packages()->orderBy('sequence')->get(['weight_g', 'length_mm', 'width_mm', 'height_mm'])->toArray(), 'items' => $items, 'quoted_minor' => $quoted, 'provider_ref' => $s->rateQuote?->provider_quote_ref,
            'customs' => $a->country === 'IN' ? null : Customs::of($o, $t)];
    }
}
