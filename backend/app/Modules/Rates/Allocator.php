<?php

namespace App\Modules\Rates;

use App\Models\AllocationDecision;
use App\Models\AllocationRule;
use App\Models\CourierService;
use App\Models\Order;
use App\Models\RateQuote;
use App\Models\RateRequest;
use App\Modules\Automation\Facts;
use App\Support\Actor;
use App\Support\Conditions;
use App\Support\Problem;

/** Chooses a courier by the seller's rules and writes down why. */
final class Allocator
{
    /** @return array{quote: ?RateQuote, rule: ?AllocationRule, why: string} */
    public static function suggest(RateRequest $req, ?Order $order): array
    {
        $quotes = RateQuote::where('rate_request_id', $req->id)->where('status', 'quoted')->get()->sortBy(fn ($q) => $q->source === 'provider_api' ? 0 : 1)->unique('courier_service_id');
        // A test courier is suggested only when no real courier is there, and never for a real store order.
        $test = CourierService::whereIn('id', $quotes->pluck('courier_service_id'))->whereHas('integrationAccount', fn ($q) => $q->where('environment', 'sandbox'))->pluck('id')->all();
        $real = $quotes->whereNotIn('courier_service_id', $test);
        if ($real->isNotEmpty() || ($order && $order->salesChannel?->type === 'connected')) {
            $quotes = $real;
        }
        $facts = $order ? Facts::order($order) : ['order' => ['payment_method' => $req->payment_method, 'cod_amount' => $req->cod_amount_minor / 100, 'total' => $req->declared_value_minor / 100, 'weight_g' => $req->actual_weight_g], 'destination' => ['postal_code' => $req->destination_postal, 'zone' => Zone::of($req->origin_postal, $req->destination_postal)]];
        foreach (AllocationRule::where('is_active', true)->orderBy('priority')->get() as $rule) {
            if (! Conditions::match($rule->conditions ?? [], $facts)) {
                continue;
            }
            $q = $quotes->when($rule->courier_service_ids, fn ($c) => $c->whereIn('courier_service_id', $rule->courier_service_ids))->when($rule->max_price_minor, fn ($c) => $c->where('total_minor', '<=', $rule->max_price_minor));
            $pick = self::pick($q, $rule->strategy, $rule->courier_service_ids ?? []);
            if ($pick) {
                return ['quote' => $pick, 'rule' => $rule, 'why' => "Rule \"{$rule->name}\" chose the {$rule->strategy} option."];
            }
        }

        return ['quote' => self::pick($quotes, 'recommended', []), 'rule' => null, 'why' => 'No rule matched, so the recommended option was chosen.'];
    }

    private static function pick($quotes, string $strategy, array $order): ?RateQuote
    {
        return match ($strategy) {
            'cheapest' => $quotes->sortBy('total_minor')->first(),
            'fastest' => $quotes->sortBy(fn ($q) => [$q->score_detail['record']['days'] ?? $q->eta_days ?? 99, $q->total_minor])->first(),
            'best_performing' => $quotes->sortByDesc(fn ($q) => $q->score_detail['record']['delivery_rate'] ?? 0)->first(),
            'fixed' => $quotes->sortBy(fn ($q) => array_search($q->courier_service_id, $order, true))->first(),
            default => $quotes->sortByDesc(fn ($q) => (float) $q->score)->first(),
        };
    }

    /** Saves the choice. A person may choose something else, but has to say why. */
    public static function decide(RateRequest $req, ?Order $order, ?RateQuote $chosen, ?string $reason): RateQuote
    {
        $s = self::suggest($req, $order);
        $manual = $chosen && $chosen->courier_service_id !== $s['quote']?->courier_service_id;
        if ($manual && $s['quote'] && ! trim((string) $reason)) {
            throw Problem::invalid('override_reason', 'The rules chose '.self::name($s['quote']).'. Give a reason for choosing another courier.', 'reason_required');
        }
        $q = $chosen ?? $s['quote'] ?? throw Problem::conflict('no_courier', 'No connected courier can carry this shipment. '.RateQuote::where('rate_request_id', $req->id)->whereNotNull('error')->limit(3)->pluck('error')->unique()->implode(' '));
        AllocationDecision::create(['rate_request_id' => $req->id, 'selected_quote_id' => $q->id, 'rule_id' => $manual ? null : $s['rule']?->id, 'is_manual_override' => $manual && $s['quote'] !== null, 'override_reason' => $manual ? ($reason ?: 'No suggestion was available') : null, 'decided_by' => Actor::current()->userId(),
            'explanation' => ['why' => $manual ? 'Chosen by hand.' : $s['why'], 'suggested_service_id' => $s['quote']?->courier_service_id, 'options' => RateQuote::where('rate_request_id', $req->id)->where('status', 'quoted')->count()]]);

        return $q;
    }

    private static function name(RateQuote $q): string
    {
        $s = CourierService::with('courier')->find($q->courier_service_id);

        return trim(($s->courier?->name ?? '').' '.$s->name);
    }
}
