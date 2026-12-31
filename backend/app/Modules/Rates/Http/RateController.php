<?php

namespace App\Modules\Rates\Http;

use App\Models\AllocationRule;
use App\Models\CourierService;
use App\Models\IntegrationAccount;
use App\Models\RateCard;
use App\Models\RateCardSlab;
use App\Models\RateCardSurcharge;
use App\Modules\Prepaid\Prepaid;
use App\Modules\Rates\Allocator;
use App\Modules\Rates\CardPricer;
use App\Modules\Rates\RateEngine;
use App\Modules\Rates\Zone;
use App\Support\Audit;
use App\Support\Conditions;
use App\Support\Listing;
use App\Support\Problem;
use App\Support\Scope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class RateController
{
    public const PACKAGES = ['packages' => 'required|array|min:1|max:20', 'packages.*.weight_g' => 'required|integer|min:1|max:1000000', 'packages.*.length_mm' => 'required|integer|min:1|max:10000', 'packages.*.width_mm' => 'required|integer|min:1|max:10000', 'packages.*.height_mm' => 'required|integer|min:1|max:10000',
        'packages.*.items' => 'nullable|array', 'packages.*.items.*.order_item_id' => 'required|uuid', 'packages.*.items.*.quantity' => 'required|integer|min:1'];

    public function compare(Request $r)
    {
        $d = $r->validate(self::PACKAGES + ['order_id' => 'nullable|uuid', 'origin.postal_code' => 'required|string|max:12', 'origin.country' => 'required|string|size:2', 'destination.postal_code' => 'required|string|max:12', 'destination.country' => 'required|string|size:2',
            'payment_method' => 'required|in:prepaid,cod', 'cod_amount_minor' => 'nullable|integer|min:0', 'declared_value_minor' => 'required|integer|min:0', 'currency' => 'required|string|size:3', 'direction' => 'nullable|in:forward,reverse']);
        $country = strtoupper($d['destination']['country']);
        if (strtoupper($d['origin']['country']) !== 'IN') {
            throw Problem::conflict('country_not_available', 'Parcels can start only in India.');
        }
        foreach ($country === 'IN' ? ['origin', 'destination'] : ['origin'] as $f) {
            if (! preg_match('/^[1-9]\d{5}$/', $d[$f]['postal_code'])) {
                throw Problem::invalid("$f.postal_code", 'A pincode has 6 digits.');
            }
        }
        $order = isset($d['order_id']) ? Scope::orders()->findOrFail($d['order_id']) : null;
        $req = RateEngine::compare(['order_id' => $order?->id, 'from' => $d['origin']['postal_code'], 'to' => $d['destination']['postal_code'], 'to_country' => $country, 'packages' => array_map(fn ($p) => array_intersect_key($p, array_flip(['weight_g', 'length_mm', 'width_mm', 'height_mm'])), $d['packages']),
            'payment_method' => $d['payment_method'], 'cod_minor' => $d['payment_method'] === 'cod' ? ($d['cod_amount_minor'] ?? $d['declared_value_minor']) : 0, 'value_minor' => $d['declared_value_minor'], 'currency' => $d['currency'], 'direction' => $d['direction'] ?? 'forward']);
        $s = Allocator::suggest($req, $order);

        return response()->json(RateEngine::present($req) + ['suggestion' => $s['quote'] ? ['quote_id' => $s['quote']->id, 'courier_service_id' => $s['quote']->courier_service_id, 'why' => $s['why']] : null]);
    }

    private const RULE = ['name' => 'required|string|max:120', 'priority' => 'required|integer|min:1|max:10000', 'conditions' => 'present|array', 'strategy' => 'required|in:cheapest,fastest,best_performing,recommended,fixed', 'courier_service_ids' => 'nullable|array|max:50', 'courier_service_ids.*' => 'uuid', 'max_price_minor' => 'nullable|integer|min:1', 'is_active' => 'boolean'];

    public function rules(Request $r)
    {
        return Listing::page($r, AllocationRule::query(), null, ['priority' => 'priority', 'created_at' => 'created_at'], 'priority');
    }

    public function storeRule(Request $r)
    {
        return $this->saveRule(new AllocationRule, $r, 201);
    }

    public function updateRule(Request $r, string $id)
    {
        return $this->saveRule(AllocationRule::findOrFail($id), $r, 200);
    }

    private function saveRule(AllocationRule $x, Request $r, int $status)
    {
        $d = $r->validate(self::RULE);
        Conditions::validate($d['conditions']);
        $ids = $d['courier_service_ids'] ?? [];
        if ($d['strategy'] === 'fixed' && ! $ids) {
            throw Problem::invalid('courier_service_ids', 'Choose at least one courier service.');
        }
        if (CourierService::whereIn('id', $ids)->count() !== count(array_unique($ids))) {
            throw Problem::invalid('courier_service_ids', 'One of the services does not exist.');
        }
        if (($d['is_active'] ?? true) && AllocationRule::where('priority', $d['priority'])->where('is_active', true)->where('id', '!=', $x->id)->exists()) {
            throw Problem::invalid('priority', 'Another active rule has this priority.', 'duplicate');
        }
        $x->fill(['courier_service_ids' => $ids] + $d + ['max_price_minor' => null]);
        Audit::save($x->exists ? 'allocation_rule.updated' : 'allocation_rule.created', $x);

        return response()->json($x->refresh(), $status);
    }

    public function deleteRule(string $id)
    {
        $x = AllocationRule::findOrFail($id);
        if (DB::table('allocation_decisions')->where('rule_id', $id)->exists()) {
            $x->is_active = false; // Past decisions still point to it.
            Audit::save('allocation_rule.turned_off', $x);
        } else {
            Audit::log('allocation_rule.deleted', $x, $x->toArray());
            $x->delete();
        }

        return response()->noContent();
    }

    public function services()
    {
        return response()->json(['data' => CourierService::with('courier', 'integrationAccount')->get()->filter(fn ($s) => $s->integrationAccount->status !== 'revoked')->map(fn ($s) => $s->only('id', 'name', 'mode', 'provider_service_code', 'supports_cod', 'supports_reverse', 'supports_multi_package', 'max_weight_g', 'volumetric_divisor', 'is_enabled', 'integration_account_id')
            + ['courier_name' => $s->courier?->name ?? $s->integrationAccount->label, 'account_label' => $s->integrationAccount->label, 'is_test' => $s->integrationAccount->environment === 'sandbox', 'has_rate_card' => CardPricer::active($s->id) !== null])->values()]);
    }

    private const SERVICE = ['name' => 'sometimes|required|string|max:120', 'mode' => 'sometimes|required|in:surface,air,express,hyperlocal,international', 'supports_cod' => 'boolean', 'supports_reverse' => 'boolean', 'supports_multi_package' => 'boolean', 'max_weight_g' => 'nullable|integer|min:1', 'volumetric_divisor' => 'sometimes|required|integer|min:1000|max:10000', 'is_enabled' => 'boolean'];

    public function updateService(Request $r, string $id)
    {
        Prepaid::guardPrices();
        $s = CourierService::findOrFail($id);
        $s->fill($r->validate(self::SERVICE));
        Audit::save('courier_service.updated', $s);

        return response()->json($s);
    }

    /** Couriers from the integration builder have no list of services, so a person adds them. */
    public function storeService(Request $r)
    {
        Prepaid::guardPrices();
        $d = $r->validate(array_map(fn ($x) => str_replace('sometimes|', '', $x), self::SERVICE) + ['integration_account_id' => 'required|uuid', 'provider_service_code' => 'required|string|max:60']);
        $a = IntegrationAccount::where('kind', 'courier')->findOrFail($d['integration_account_id']);
        if (! $a->custom_connector_version_id) {
            throw Problem::conflict('fixed_services', 'The services of this courier are fixed by its connector.');
        }
        $s = new CourierService($d);
        Audit::save('courier_service.created', $s);

        return response()->json($s, 201);
    }

    // ---- Contracts

    private static function card(RateCard $c): array
    {
        return $c->only('id', 'name', 'currency', 'valid_from', 'valid_to', 'fuel_bp', 'gst_bp', 'cod_fixed_minor', 'cod_bp', 'status', 'courier_service_id', 'integration_account_id', 'created_at') + ['service_name' => $c->courierService->name, 'account_label' => $c->integrationAccount->label,
            'slabs' => $c->rateCardSlabs->sortBy(['direction', 'zone', 'base_weight_g'])->values()->map(fn ($s) => $s->only('id', 'zone', 'direction', 'base_weight_g', 'base_price_minor', 'step_weight_g', 'step_price_minor')), 'surcharges' => $c->rateCardSurcharges->map(fn ($s) => $s->only('code', 'calculation', 'value', 'condition'))];
    }

    public function cards(Request $r)
    {
        return Listing::page($r, Listing::filter($r, RateCard::with('courierService', 'integrationAccount', 'rateCardSlabs', 'rateCardSurcharges'), ['status', 'courier_service_id']), self::card(...));
    }

    public function storeCard(Request $r)
    {
        return $this->saveCard(new RateCard, $r, 201);
    }

    public function updateCard(Request $r, string $id)
    {
        $c = RateCard::findOrFail($id);
        if ($c->status !== 'draft') {
            throw Problem::conflict('card_locked', 'Prices already in use are never changed. Make a new card with a new start date.');
        }

        return $this->saveCard($c, $r, 200);
    }

    private function saveCard(RateCard $c, Request $r, int $status)
    {
        Prepaid::guardPrices();
        $d = $r->validate(['name' => 'required|string|max:120', 'courier_service_id' => 'required|uuid', 'currency' => 'string|size:3', 'valid_from' => 'required|date', 'valid_to' => 'nullable|date|after_or_equal:valid_from', 'fuel_bp' => 'integer|min:0|max:10000', 'gst_bp' => 'required|integer|min:0|max:5000', 'cod_fixed_minor' => 'integer|min:0', 'cod_bp' => 'integer|min:0|max:5000',
            'slabs' => 'array|max:500', 'slabs.*.zone' => ['required', 'regex:/^([A-E]|INT|[A-Z]{2})$/'], 'slabs.*.direction' => 'required|in:forward,reverse,rto', 'slabs.*.base_weight_g' => 'required|integer|min:1', 'slabs.*.base_price_minor' => 'required|integer|min:0', 'slabs.*.step_weight_g' => 'required|integer|min:1', 'slabs.*.step_price_minor' => 'required|integer|min:0',
            'surcharges' => 'array|max:50', 'surcharges.*.code' => 'required|string|max:60|distinct', 'surcharges.*.calculation' => 'required|in:fixed,percent,per_kg', 'surcharges.*.value' => 'required|integer|min:0', 'surcharges.*.condition' => 'nullable|array']);

        return DB::transaction(function () use ($c, $d, $status) {
            $s = CourierService::findOrFail($d['courier_service_id']);
            $c->fill(array_diff_key($d, ['slabs' => 1, 'surcharges' => 1]) + ['currency' => 'INR', 'integration_account_id' => $s->integration_account_id]);
            Audit::save($c->exists ? 'rate_card.updated' : 'rate_card.created', $c);
            foreach (['slabs' => RateCardSlab::class, 'surcharges' => RateCardSurcharge::class] as $k => $m) {
                if (isset($d[$k])) {
                    $m::where('rate_card_id', $c->id)->delete();
                    foreach ($d[$k] as $x) {
                        $m::create(['rate_card_id' => $c->id] + $x);
                    }
                }
            }

            return response()->json(self::card($c->refresh()), $status);
        });
    }

    public function activateCard(string $id)
    {
        Prepaid::guardPrices();

        return DB::transaction(function () use ($id) {
            $c = RateCard::where('status', 'draft')->findOrFail($id);
            if (! RateCardSlab::where('rate_card_id', $c->id)->where('direction', 'forward')->exists()) {
                throw Problem::conflict('no_prices', 'Add at least one forward price first.');
            }
            foreach (RateCard::where('courier_service_id', $c->courier_service_id)->where('status', 'active')->get() as $old) {
                if ($old->valid_from->lt($c->valid_from)) {
                    if (! $old->valid_to || $old->valid_to->gte($c->valid_from)) {
                        $old->valid_to = $c->valid_from->subDay();
                        Audit::save('rate_card.ended', $old);
                    }
                } elseif (! $c->valid_to || $old->valid_from->lte($c->valid_to)) {
                    throw Problem::conflict('overlap', "The active card \"{$old->name}\" covers the same dates.");
                }
            }
            $c->status = 'active';
            Audit::save('rate_card.activated', $c);

            return response()->json(self::card($c->refresh()));
        });
    }

    public function retireCard(string $id)
    {
        Prepaid::guardPrices();
        $c = RateCard::findOrFail($id);
        $c->status = 'retired';
        Audit::save('rate_card.retired', $c);

        return response()->json(self::card($c));
    }

    public function tryCard(Request $r, string $id)
    {
        $d = $r->validate(['from' => 'required|digits:6', 'to' => 'required_without:to_country|nullable|digits:6', 'to_country' => 'nullable|string|size:2', 'weight_g' => 'required|integer|min:1', 'cod_minor' => 'integer|min:0', 'direction' => 'in:forward,reverse,rto']);
        $z = Zone::of($d['from'], $d['to'] ?? '', strtoupper($d['to_country'] ?? 'IN'));

        return response()->json(['zone' => $z, 'price' => CardPricer::price(RateCard::findOrFail($id), $z, $d['direction'] ?? 'forward', $d['weight_g'], $d['cod_minor'] ?? 0, Zone::remote($d['to'] ?? ''))]);
    }
}
