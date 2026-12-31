<?php

namespace App\Modules\Connectors\Custom;

use App\Modules\Orders\OrderIngestor;
use App\Support\Problem;
use App\Support\SafeUrl;
use Illuminate\Support\Facades\Validator;

/** Checks what people write in the integration builder and turns it into the stored form. */
final class Definition
{
    public const STEPS = [
        'channel' => ['check', 'orders', 'order', 'take', 'fulfil'],
        'courier' => ['check', 'rates', 'book', 'book_return', 'label', 'cancel', 'track', 'ndr_reattempt', 'ndr_reschedule', 'ndr_update_address', 'ndr_update_phone', 'ndr_return_to_origin'],
    ];

    private const STATUSES = ['info', 'pickup_scheduled', 'picked_up', 'in_transit', 'out_for_delivery', 'ndr', 'delivered', 'rto_initiated', 'rto_in_transit', 'rto_delivered', 'lost', 'damaged', 'cancelled'];

    public static function from(array $d): array
    {
        $steps = [...self::STEPS['channel'], ...self::STEPS['courier']];
        $ops = [];
        foreach ($d['operations'] ?? [] as $k => $o) {
            $name = is_int($k) ? ($o['name'] ?? '') : $k;
            $at = "operations.$k";
            if (! in_array($name, $steps, true)) {
                throw Problem::invalid("$at.name", 'Unknown step. Use one of: '.implode(', ', array_unique($steps)).'.');
            }
            $method = strtoupper($o['method'] ?? 'GET');
            if (! in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                throw Problem::invalid("$at.method", 'Use GET, POST, PUT, PATCH or DELETE.');
            }
            $path = trim((string) ($o['path'] ?? ''));
            if ($path === '' || str_contains($path, '://') || str_starts_with($path, '//') || str_contains($path, '..')) {
                throw Problem::invalid("$at.path", 'Write the path after the base address, for example /v1/orders.');
            }
            $x = array_intersect_key($o, array_flip(['headers', 'query', 'body', 'format', 'success', 'response', 'list', 'paged', 'event', 'status_map']));
            // The public API names: request_mapping fills the request, response_mapping reads the answer.
            if (isset($o['request_mapping'])) {
                $x[isset($o['graphql']) ? 'variables' : ($method === 'GET' ? 'query' : 'body')] ??= $o['request_mapping'];
            }
            if (isset($o['response_mapping'])) {
                $x['response'] ??= $o['response_mapping'];
            }
            if (isset($o['graphql'])) {
                $q = trim(is_string($o['graphql']) ? $o['graphql'] : '');
                if (! preg_match('/^(#.*\n\s*)*(query|mutation|fragment|\{)/', $q)) {
                    throw Problem::invalid("$at.graphql", 'Start with query or mutation.');
                }
                if (preg_match('/\{\{\s*[\w.|]+\s*\}\}/', $q)) {
                    throw Problem::invalid("$at.graphql", 'Do not put {{values}} into the query text. Use a GraphQL variable and fill it under "variables".');
                }
                if (isset($x['body']) || (isset($o['method']) && $method !== 'POST')) {
                    throw Problem::invalid("$at.graphql", 'A GraphQL call is a POST without its own body.');
                }
                $method = 'POST';
                $x['graphql'] = $q;
                $x['variables'] ??= $o['variables'] ?? [];
            }
            foreach (['headers', 'query', 'response', 'event', 'status_map', 'success', 'variables'] as $f) {
                if (isset($x[$f]) && ! is_array($x[$f])) {
                    throw Problem::invalid("$at.$f", "\"$f\" must be a JSON object.");
                }
            }
            if (isset($x['success']) && empty($x['success']['path'])) {
                throw Problem::invalid("$at.success", 'The success rule needs a path.');
            }
            foreach ($x['status_map'] ?? [] as $from => $to) {
                if (! in_array($to, self::STATUSES, true)) {
                    throw Problem::invalid("$at.status_map", "\"$to\" is not one of our statuses: ".implode(', ', self::STATUSES).'.');
                }
            }
            if (in_array($name, ['book', 'book_return'], true) && empty($x['response']['awb'])) {
                throw Problem::invalid("$at.response", 'The booking step must say where the AWB is in the answer.');
            }
            if ($name === 'track' && (empty($x['event']['status']) || empty($x['event']['at']))) {
                throw Problem::invalid("$at.event", 'The tracking step must say where the status and the time (at) are.');
            }
            self::rules("$at.response", $x['response'] ?? []);
            self::rules("$at.event", $x['event'] ?? []);
            $ops[$name] = ['method' => $method, 'path' => $path] + array_filter($x, fn ($v) => $v !== null && $v !== [] && $v !== '');
        }
        if (! $ops && empty($d['mapping'])) {
            throw Problem::invalid('operations', 'Add at least one step.');
        }
        $out = ['operations' => $ops];
        foreach (['headers', 'auth', 'mapping', 'webhook'] as $f) {
            if (! empty($d[$f])) {
                if (! is_array($d[$f])) {
                    throw Problem::invalid($f, "\"$f\" must be a JSON object.");
                }
                $out[$f] = $d[$f];
            }
        }
        if (! empty($d['webhook_mapping'])) {
            $out['mapping'] ??= $d['webhook_mapping'];
        }
        self::rules('mapping.order', $out['mapping']['order'] ?? []);
        self::rules('mapping.item', $out['mapping']['item'] ?? []);
        if (! empty($out['auth']['token_url'])) {
            SafeUrl::check($out['auth']['token_url'], 'auth.token_url');
        } elseif (($d['auth_type'] ?? '') === 'oauth2') {
            throw Problem::invalid('auth.token_url', 'Write the address that gives out the token.');
        }
        foreach ($d['fields'] ?? [] as $k => $f) {
            if (! preg_match('/^[a-z][a-z0-9_]{0,40}$/', $f['key'] ?? '')) {
                throw Problem::invalid("fields.$k.key", 'A field key has only small letters, digits and _.');
            }
            $out['fields'][] = ['key' => $f['key'], 'label' => mb_substr($f['label'] ?? $f['key'], 0, 80), 'type' => ($f['type'] ?? '') === 'password' ? 'password' : 'text', 'required' => (bool) ($f['required'] ?? false)];
        }
        if (strlen(json_encode($out)) > 200_000) {
            throw Problem::invalid('operations', 'This connector is too large.');
        }

        return $out;
    }

    private static function rules(string $at, array $rules): void
    {
        try {
            Mapper::read(['x' => 1], array_map(fn ($r) => is_array($r) ? ['value' => '1'] + $r : $r, $rules));
        } catch (\InvalidArgumentException $e) {
            throw Problem::invalid($at, $e->getMessage());
        } catch (\Throwable) {
            throw Problem::invalid($at, 'A rule must be a path, or an object with "path".');
        }
    }

    /** @return array{succeeded: bool, checks: list<array>, result: mixed} */
    public static function tryOut(string $kind, array $def, ?string $step, ?array $sample): array
    {
        $checks = [];
        $say = function (string $name, bool $ok, string $m) use (&$checks) {
            $checks[] = ['name' => $name, 'passed' => $ok, 'message' => $m];
        };
        foreach ($kind === 'courier' ? ['check', 'book', 'track', 'cancel'] : ['check', 'orders'] as $need) {
            $say("Step \"$need\"", isset($def['operations'][$need]), isset($def['operations'][$need]) ? 'It is there.' : 'It is missing, so this function will be shown as not available.');
        }
        $result = null;
        try {
            if ($sample !== null && $kind === 'channel') {
                $list = data_get($sample, $def['operations']['orders']['list'] ?? '') ?? $sample;
                $one = is_array($list) && array_is_list($list) ? ($list[0] ?? []) : $list;
                $result = CustomChannel::normalise((array) $one, $def['mapping'] ?? []);
                $v = Validator::make($result, OrderIngestor::RULES);
                $say('Order', ! $v->fails(), $v->fails() ? implode(' ', array_slice($v->errors()->all(), 0, 5)) : 'The sample becomes a complete order.');
            } elseif ($sample !== null && $step && isset($def['operations'][$step])) {
                $op = $def['operations'][$step];
                if ($step === 'track') {
                    $list = ($op['list'] ?? '') === '' ? [$sample] : (array) data_get($sample, $op['list'], []);
                    $result = array_map(function ($e) use ($op) {
                        $m = Mapper::read((array) $e, $op['event']);

                        return $m + ['canonical' => $op['status_map'][$m['status'] ?? ''] ?? 'info'];
                    }, array_values($list));
                    $ok = $result && ! empty($result[0]['status']) && ! empty($result[0]['at']);
                    $say('Tracking', $ok, $ok ? count($result).' scans found.' : 'No scan with a status and a time was found.');
                } else {
                    $result = Mapper::read($sample, $op['response'] ?? []);
                    if (str_starts_with($step, 'book')) {
                        $say('AWB', ! empty($result['awb']), empty($result['awb']) ? 'No AWB was found in the sample. A real answer like this would never count as booked.' : 'The AWB is '.$result['awb'].'.');
                    }
                }
            }
        } catch (\Throwable $e) {
            $say('Mapping', false, $e instanceof \InvalidArgumentException ? $e->getMessage() : 'The mapping does not fit the sample.');
        }

        return ['succeeded' => ! array_filter($checks, fn ($c) => ! $c['passed'] && ! str_starts_with($c['name'], 'Step')), 'checks' => $checks, 'result' => $result];
    }
}
