<?php

namespace App\Modules\Connectors\Custom;

use App\Modules\Connectors\ChannelAdapter;
use App\Modules\Connectors\Result;

/** A store connected through the integration builder. */
final class CustomChannel extends ChannelAdapter
{
    public static function code(): string
    {
        return 'custom';
    }

    public static function fields(): array
    {
        return [];
    }

    private function api(): CustomHttp
    {
        return CustomHttp::for($this->account, $this->http);
    }

    public function check(): Result
    {
        $api = $this->api();
        $op = $api->has('check') ? 'check' : 'orders';
        $r = $api->run($op, ['since' => now()->subHour()->toIso8601ZuluString(), 'page' => 1]);

        return $api->succeeded($op, $r) ? Result::ok([], $r->requestId) : $r->failure();
    }

    public function changedOrders(?string $cursor, ?string $since): Result
    {
        $api = $this->api();
        if (! $api->has('orders')) {
            return Result::unavailable('This connector has no step for reading orders. Send them to the Auxoraship API instead.');
        }
        [$from, $page] = array_pad(explode('|', $cursor ?? (($since ?? now()->subDay()->toIso8601ZuluString()).'|1')), 2, '1');
        $started = now()->toIso8601ZuluString();
        $r = $api->run('orders', ['since' => $from, 'page' => (int) $page]);
        if (! $api->succeeded('orders', $r)) {
            return $r->failure();
        }
        $op = $api->definition['operations']['orders'];
        $list = ($op['list'] ?? '') === '' ? $r->json() : $r->json($op['list'], []);
        $orders = array_map(fn ($o) => self::normalise($o, $api->definition['mapping'] ?? []), array_values((array) $list));
        $more = ! empty($op['paged']) && count($orders) > 0 && $page < 200;

        return Result::ok(['orders' => $orders, 'more' => $more, 'cursor' => $more ? "$from|".($page + 1) : "$started|1"], $r->requestId);
    }

    public static function normalise(array $o, array $mapping): array
    {
        $items = array_map(fn ($i) => Mapper::read($i, $mapping['item'] ?? []), array_values((array) data_get($o, $mapping['items_path'] ?? 'items', [])));

        return Mapper::read($o, $mapping['order'] ?? []) + ['items' => $items];
    }

    public function order(string $externalId): Result
    {
        $api = $this->api();
        if (! $api->has('order')) {
            return Result::unavailable('This connector has no step for reading one order.');
        }
        $r = $api->run('order', ['id' => $externalId]);
        $root = $api->definition['operations']['order']['list'] ?? '';

        return $api->succeeded('order', $r) ? Result::ok(['order' => self::normalise($root ? $r->json($root, []) : $r->json(), $api->definition['mapping'] ?? [])], $r->requestId) : $r->failure();
    }

    public function canHandOver(): bool
    {
        return $this->api()->has('take');
    }

    public function handOver(string $externalId): Result
    {
        $api = $this->api();
        $r = $api->run('take', ['id' => $externalId]);
        if ($api->succeeded('take', $r)) {
            return Result::ok([], $r->requestId);
        }
        $why = $r->json('error');

        return is_string($why) && $why !== '' ? Result::refused('refused', mb_substr($why, 0, 200), $r->requestId) : $r->failure();
    }

    public function fulfil(array $f): Result
    {
        $api = $this->api();
        if (! $api->has('fulfil')) {
            return Result::unavailable('This connector has no step for sending tracking back.');
        }
        $r = $api->run('fulfil', $f + ['awb' => $f['awbs'][0] ?? null]);

        return $api->succeeded('fulfil', $r) ? Result::ok([], $r->requestId) : $r->failure();
    }

    public function verifyWebhook(array $headers, string $body, string $secret): bool
    {
        $sig = $headers['x-signature'][0] ?? $headers['x-hub-signature-256'][0] ?? '';

        return hash_equals(hash_hmac('sha256', $body, $secret), preg_replace('/^sha256=/', '', $sig));
    }

    public function parseWebhook(array $headers, array $body): array
    {
        $d = $this->api()->definition;
        $root = $d['webhook']['list'] ?? '';
        $o = $root ? data_get($body, $root) : $body;

        return ['topic' => 'order', 'event_id' => $headers['x-event-id'][0] ?? null, 'order' => is_array($o) ? self::normalise($o, $d['mapping'] ?? []) : null, 'order_id' => null];
    }

    public static function webhookHelp(): string
    {
        return 'Send the order as JSON to this URL. Put the hex HMAC-SHA256 of the body, made with the secret, in the X-Signature header.';
    }
}
