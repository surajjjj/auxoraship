<?php

use App\Http\Middleware as M;
use App\Support\Problem;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // The same endpoints serve customers (API key) and the panel (session cookie).
            Route::prefix('v1')->middleware([M\ApiKeyAuth::class, M\Idempotency::class])->group(base_path('routes/api.php'));
            Route::prefix('panel')->middleware('web')->group(function () {
                Route::group([], base_path('routes/auth.php'));
                Route::prefix('v1')->middleware([M\PanelAuth::class, M\Idempotency::class])->group(function () {
                    Route::group([], base_path('routes/api.php'));
                    Route::group([], base_path('routes/panel.php'));
                });
            });
            Route::group([], base_path('routes/public.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(M\RequestId::class);
        $middleware->append(M\SecurityHeaders::class);
        $middleware->alias(['scope' => M\RequireScope::class]);
        $middleware->trustProxies(at: explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1')));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([Problem::class]);
        $exceptions->render(function (Throwable $e) {
            return match (true) {
                $e instanceof Problem => $e->render(),
                $e instanceof ValidationException => Problem::response(422, 'invalid', $e->validator->errors()->first(), collect($e->errors())
                    ->flatMap(fn ($m, $f) => array_map(fn ($x) => ['field' => $f, 'code' => 'invalid', 'message' => $x], $m))->values()->all()),
                $e instanceof ModelNotFoundException => Problem::notFound(preg_replace('/(?<!^)[A-Z]/', ' $0', class_basename($e->getModel())))->render(),
                $e instanceof AuthenticationException => Problem::response(401, 'unauthenticated', 'Sign in first.'),
                $e instanceof TokenMismatchException => Problem::response(419, 'session_expired', 'Your session has expired. Reload the page.'),
                $e instanceof ThrottleRequestsException => Problem::response(429, 'rate_limited', 'Too many requests. Wait a moment and try again.', [], $e->getHeaders()),
                // A bad UUID in the URL is simply a record that does not exist.
                $e instanceof QueryException && $e->getCode() === '22P02' => Problem::notFound()->render(),
                $e instanceof QueryException && $e->getCode() === '23505' => Problem::response(409, 'duplicate', 'This already exists.'),
                $e instanceof HttpExceptionInterface => Problem::response($e->getStatusCode(), 'http_'.$e->getStatusCode(), $e->getMessage() ?: 'The request could not be completed.', [], $e->getHeaders()),
                config('app.debug') => null,
                default => Problem::response(500, 'server_error', 'Something went wrong on our side. The error has been recorded.'),
            };
        });
    })->create();
