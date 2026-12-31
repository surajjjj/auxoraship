<?php

use App\Modules\Connectors\Http\OneClickController;
use App\Modules\Events\ReceiveWebhook;
use App\Modules\Files\Http\FileController;
use App\Modules\OAuth\OAuthController;
use App\Modules\Prepaid\Http\WalletController;
use App\Modules\Tracking\Http\PublicController;
use Illuminate\Support\Facades\Route;

// Stores and couriers call this. The token names the account and the signature proves the sender.
Route::post('hooks/{token}', ReceiveWebhook::class)->where('token', '[a-z0-9]{20,80}');

Route::get('hooks/{token}', [ReceiveWebhook::class, 'hello'])->where('token', '[a-z0-9]{20,80}')->middleware('throttle:30,1');

Route::middleware('signed')->group(function () {
    Route::get('files/{tenant}/{id}', [FileController::class, 'show'])->name('files.show')->whereUuid(['tenant', 'id']);
    Route::get('files/{tenant}/reports/{id}', [FileController::class, 'showReport'])->name('files.report')->whereUuid(['tenant', 'id']);
});

// Other companies' apps exchange their code here. No session and no cookie is used.
Route::middleware('throttle:60,1')->group(function () {
    Route::post('oauth/token', [OAuthController::class, 'token']);
    Route::post('oauth/revoke', [OAuthController::class, 'revoke']);
});

// A WooCommerce store sends its new key here after the owner clicked Approve. The unguessable attempt number is the proof.
Route::post('public/connect/woocommerce', [OneClickController::class, 'woocommerce'])->middleware('throttle:60,1');

// Razorpay says that a recharge is paid. The signature proves the sender.
Route::post('public/razorpay', [WalletController::class, 'webhook'])->middleware('throttle:300,1');

Route::get('public/track/{token}', [PublicController::class, 'show'])->middleware('throttle:60,1');
Route::post('public/track/{token}/ask', [PublicController::class, 'ask'])->middleware('throttle:6,1');
Route::get('public/confirm/{token}', [PublicController::class, 'cod'])->middleware('throttle:60,1');
Route::post('public/confirm/{token}', [PublicController::class, 'answerCod'])->middleware('throttle:10,1');
Route::get('/', fn () => response()->json(['name' => 'Auxoraship API', 'version' => 'v1']));
