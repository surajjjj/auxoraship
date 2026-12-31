<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use App\Support\Actor;
use App\Support\Problem;
use App\Support\Tenancy;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The same key with the same body gets the first answer again for 24 hours. */
final class Idempotency
{
    public function handle(Request $request, Closure $next)
    {
        if (! $request->isMethod('POST')) {
            return $next($request);
        }
        $actor = Actor::current();
        $key = $request->header('Idempotency-Key');
        if (! $key) {
            if ($actor->type === 'api_client') {
                throw new Problem(400, 'idempotency_key_required', 'Send an Idempotency-Key header with a unique value for this action.');
            }

            return $next($request);
        }
        if (strlen($key) > 200) {
            throw Problem::invalid('Idempotency-Key', 'Use at most 200 characters.');
        }
        $files = array_map(fn ($f) => is_array($f) ? '' : hash_file('sha256', $f->getRealPath()), $request->allFiles());
        $hash = hash('sha256', $request->path()."\n".$request->getContent().json_encode($request->post()).json_encode($files), true);
        $client = $actor->type === 'api_client' ? $actor->id : null;
        $scoped = $client ? $key : $actor->id.':'.$key;

        IdempotencyKey::where('key', $scoped)->where('api_client_id', $client)->where('expires_at', '<', now())->delete();
        $new = DB::table('idempotency_keys')->insertOrIgnore([
            'tenant_id' => Tenancy::require(), 'api_client_id' => $client, 'key' => $scoped, 'method' => 'POST',
            'path' => $request->path(), 'request_hash' => '\\x'.bin2hex($hash), 'expires_at' => now()->addDay(),
        ]);
        $row = IdempotencyKey::where('key', $scoped)->where('api_client_id', $client)->firstOrFail();
        if (! $new) {
            if (! hash_equals($row->request_hash, $hash)) {
                throw new Problem(422, 'idempotency_key_reused', 'This Idempotency-Key was already used with different data.');
            }
            if ($row->response_status === null) {
                throw Problem::conflict('request_in_progress', 'The first request with this key is still running.');
            }

            return response()->json($row->response_body, $row->response_status, ['Idempotent-Replay' => 'true']);
        }
        $response = null;
        try {
            return $response = $next($request);
        } finally {
            // Server errors may be tried again with the same key. Everything else is remembered.
            if ($response instanceof JsonResponse && $response->getStatusCode() < 500 && ! in_array($response->getStatusCode(), [401, 403, 429], true)) {
                $row->update(['response_status' => $response->getStatusCode(), 'response_body' => $response->getData(true)]);
            } else {
                $row->delete();
            }
        }
    }
}
