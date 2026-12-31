<?php

namespace App\Http\Middleware;

use App\Models\ApiClient;
use App\Models\Tenant;
use App\Support\Actor;
use App\Support\PgArray;
use App\Support\Problem;
use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\IpUtils;

final class ApiKeyAuth
{
    public function handle(Request $request, Closure $next)
    {
        $started = hrtime(true);
        if (! preg_match('/^(ax_(?:live|test)_[a-z0-9]{12})_([A-Za-z0-9]{40})$/', (string) $request->bearerToken(), $m)) {
            throw new Problem(401, 'invalid_api_key', 'Send your API key as "Authorization: Bearer ax_live_…".');
        }
        $row = DB::selectOne("select tenant_id, api_key_id, api_client_id, encode(key_hash, 'hex') as hash, scopes from resolve_api_key(?)", [$m[1]]);
        if (! $row || ! hash_equals($row->hash, hash('sha256', $m[2]))) {
            throw new Problem(401, 'invalid_api_key', 'This API key is wrong, expired or revoked.');
        }
        Tenancy::set($row->tenant_id);
        if (in_array(Tenant::whereKey($row->tenant_id)->value('status'), ['suspended', 'closed'], true)) {
            throw new Problem(403, 'company_suspended', 'This company account is switched off. Contact Auxoraship support.');
        }
        $client = ApiClient::findOrFail($row->api_client_id);
        if ($client->allowed_ips && ! IpUtils::checkIp((string) $request->ip(), $client->allowed_ips)) {
            throw new Problem(403, 'ip_not_allowed', 'This API key may not be used from your IP address.');
        }
        $limit = $client->rate_limit_per_minute;
        $key = 'api:'.$client->id;
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            throw new Problem(429, 'rate_limited', "The limit is $limit requests per minute.", [], ['Retry-After' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key);
        Actor::become(new Actor('api_client', $client->id, PgArray::parse($row->scopes), $client->environment));

        // A sandbox key sees only sandbox orders, and none of the pages with real buyers or money.
        if ($client->environment === 'sandbox' && ! $request->is('v1/orders', 'v1/orders/*', 'v1/shipments', 'v1/shipments/*', 'v1/labels', 'v1/jobs/*', 'v1/tracking/*', 'v1/rates/*', 'v1/warehouses', 'v1/connectors', 'v1/connectors/*', 'v1/webhook-*', 'v1/ndr-cases', 'v1/ndr-cases/*', 'v1/rtos', 'v1/returns', 'v1/returns/*', 'v1/files')) {
            throw new Problem(403, 'live_key_needed', 'This address works only with a live API key.');
        }

        $response = $next($request);
        $response->headers->set('X-RateLimit-Limit', (string) $limit);
        $response->headers->set('X-RateLimit-Remaining', (string) RateLimiter::remaining($key, $limit));
        $ms = (int) ((hrtime(true) - $started) / 1e6);
        DB::statement(
            'insert into api_usage_daily (tenant_id, api_client_id, usage_date, route, request_count, error_count, p95_ms) values (?, ?, current_date, ?, 1, ?, ?)
             on conflict (tenant_id, api_client_id, usage_date, route) do update set request_count = api_usage_daily.request_count + 1,
             error_count = api_usage_daily.error_count + excluded.error_count, p95_ms = greatest(api_usage_daily.p95_ms, excluded.p95_ms)',
            [$row->tenant_id, $client->id, $request->method().' /'.$request->route()?->uri(), $response->getStatusCode() >= 400 ? 1 : 0, $ms]
        );
        DB::update("update api_keys set last_used_at = now() where id = ? and (last_used_at is null or last_used_at < now() - interval '1 minute')", [$row->api_key_id]);

        return $response;
    }
}
