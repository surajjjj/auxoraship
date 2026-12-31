<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class SecurityHeaders
{
    public function handle(Request $request, Closure $next)
    {
        $r = $next($request);
        foreach ([
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
        ] as $k => $v) {
            if (! $r->headers->has($k) && ! $request->is('horizon*')) {
                $r->headers->set($k, $v);
            }
        }
        if ($request->isSecure()) {
            $r->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        if ($request->is('panel/*', 'v1/*')) {
            $r->headers->set('Cache-Control', 'no-store, private');
        }

        return $r;
    }
}
