<?php

namespace App\Http\Middleware;

use App\Support\Actor;
use App\Support\Settings;
use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class RequestId
{
    public function handle(Request $request, Closure $next)
    {
        $id = (string) Str::uuid7();
        $request->attributes->set('request_id', $id);
        Log::withContext(['request_id' => $id]);
        Settings::forget();
        $response = $next($request);
        $response->headers->set('X-Request-Id', $id);

        return $response;
    }

    public function terminate(): void
    {
        if (Tenancy::id() && ! app()->runningUnitTests()) {
            Tenancy::set(null);
        }
        Actor::become(new Actor);
    }
}
