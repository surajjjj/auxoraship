<?php

namespace App\Support;

/** Rule conditions: {"all": [...]} , {"any": [...]} (they can be nested) or {"field": "order.total", "op": "gt", "value": 100}. */
final class Conditions
{
    public const OPS = ['eq' => 'is', 'neq' => 'is not', 'in' => 'is one of', 'not_in' => 'is none of', 'gt' => 'is more than', 'gte' => 'is at least', 'lt' => 'is less than', 'lte' => 'is at most', 'contains' => 'contains', 'exists' => 'is filled', 'missing' => 'is empty'];

    public const FIELDS = [
        'order.total' => ['Order value (₹)', 'number'], 'order.cod_amount' => ['COD amount (₹)', 'number'], 'order.payment_method' => ['Payment', 'cod,partial_cod,prepaid'], 'order.channel' => ['Store', 'text'], 'order.tags' => ['Order tag', 'text'], 'order.weight_g' => ['Weight (g)', 'number'], 'order.items' => ['Number of pieces', 'number'], 'order.skus' => ['SKU', 'text'],
        'destination.postal_code' => ['Pincode', 'text'], 'destination.city' => ['City', 'text'], 'destination.state' => ['State', 'text'], 'destination.zone' => ['Zone', 'A,B,C,D,E'], 'destination.address_quality' => ['Address check', 'ok,warning,invalid'],
        'customer.order_count' => ['Orders by this buyer', 'number'], 'customer.rto_count' => ['Returned parcels of this buyer', 'number'], 'customer.is_blocked' => ['Buyer is blocked', 'yes_no'],
        'risk.rto' => ['RTO risk (0 to 1)', 'number'], 'risk.cod_fraud' => ['COD fraud signals (0 to 1)', 'number'],
        'shipment.status' => ['Shipment status', 'text'], 'shipment.courier' => ['Courier', 'text'], 'shipment.cost' => ['Shipping cost (₹)', 'number'], 'shipment.days_late' => ['Days late', 'number'],
        'ndr.reason' => ['NDR reason', 'customer_unavailable,refused,address_issue,phone_unreachable,cod_not_ready,reschedule,out_of_area,other'], 'ndr.attempts' => ['Delivery attempts', 'number'],
    ];

    public static function validate(array $c, string $field = 'conditions', int $depth = 0): void
    {
        if ($c === []) {
            return;
        }
        if ($depth > 4) {
            throw Problem::invalid($field, 'The groups are nested too deep.');
        }
        foreach (['all', 'any'] as $g) {
            if (array_key_exists($g, $c)) {
                if (! is_array($c[$g]) || count($c) !== 1 || count($c[$g]) > 50) {
                    throw Problem::invalid($field, 'A group holds a list of conditions.');
                }
                foreach ($c[$g] as $x) {
                    self::validate((array) $x, $field, $depth + 1);
                }

                return;
            }
        }
        if (! isset(self::FIELDS[$c['field'] ?? '']) || ! isset(self::OPS[$c['op'] ?? ''])) {
            throw Problem::invalid($field, 'Unknown field or comparison: '.($c['field'] ?? '?').' '.($c['op'] ?? '?').'.');
        }
        if (! in_array($c['op'], ['exists', 'missing'], true) && ! array_key_exists('value', $c)) {
            throw Problem::invalid($field, 'A value is missing for '.self::FIELDS[$c['field']][0].'.');
        }
    }

    public static function match(array $c, array $data): bool
    {
        if ($c === []) {
            return true;
        }
        if (isset($c['all'])) {
            foreach ($c['all'] as $x) {
                if (! self::match($x, $data)) {
                    return false;
                }
            }

            return true;
        }
        if (isset($c['any'])) {
            foreach ($c['any'] as $x) {
                if (self::match($x, $data)) {
                    return true;
                }
            }

            return $c['any'] === [];
        }
        $have = data_get($data, $c['field']);
        $want = $c['value'] ?? null;
        $low = fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : mb_strtolower(trim((string) $v));
        $list = array_map($low, is_array($want) ? $want : explode(',', (string) (is_bool($want) ? $low($want) : $want)));
        $mine = is_array($have) ? array_map($low, $have) : ($have === null ? [] : [$low($have)]);
        $empty = $have === null || $have === '' || $have === [];

        return match ($c['op']) {
            'exists' => ! $empty, 'missing' => $empty,
            'eq', 'in' => (bool) array_intersect($mine, $list),
            'neq', 'not_in' => ! array_intersect($mine, $list),
            'contains' => (bool) array_filter($mine, fn ($m) => (bool) array_filter($list, fn ($w) => $w !== '' && str_contains($m, $w))),
            // A number that is not known never matches, so a rule does not act on a guess.
            'gt' => is_numeric($have) && $have > (float) $want, 'gte' => is_numeric($have) && $have >= (float) $want,
            'lt' => is_numeric($have) && $have < (float) $want, 'lte' => is_numeric($have) && $have <= (float) $want,
        };
    }
}
