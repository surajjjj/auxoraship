<?php

use App\Modules\Connectors\Http\OneClickController;
use App\Modules\Platform\Http\AuthController;
use App\Modules\Platform\Http\HealthController;
use App\Modules\Platform\Http\MeController;
use Illuminate\Support\Facades\Route;

Route::get('csrf', fn () => response()->json(['ok' => true]));
Route::get('config', [AuthController::class, 'config']);
Route::middleware('throttle:10,1')->group(function () {
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login']);
    Route::post('login/mfa', [AuthController::class, 'mfa']);
    Route::post('forgot-password', [AuthController::class, 'forgot']);
    Route::post('reset-password', [AuthController::class, 'reset']);
    Route::post('invites/accept', [AuthController::class, 'acceptInvite']);
});
Route::get('invites/{token}', [AuthController::class, 'invite'])->middleware('throttle:30,1');
Route::post('logout', [AuthController::class, 'logout']);
Route::get('companies', [AuthController::class, 'companies']);
Route::post('companies/switch', [AuthController::class, 'switch']);
Route::get('platform/tenants', [MeController::class, 'platformTenants']);
Route::post('platform/tenants/{id}/status', [MeController::class, 'platformStatus']);
Route::get('platform/health', [HealthController::class, 'show']);
Route::put('platform/alerts', [HealthController::class, 'save'])->middleware('throttle:20,1');
Route::post('platform/alerts/test', [HealthController::class, 'test'])->middleware('throttle:5,1');
Route::get('platform/apps', [OneClickController::class, 'apps']);
Route::put('platform/apps/{code}', [OneClickController::class, 'saveApp'])->middleware('throttle:20,1');
