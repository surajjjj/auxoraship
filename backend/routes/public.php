<?php

use App\Modules\Events\ReceiveWebhook;
use App\Modules\Files\Http\FileController;
use App\Modules\Tracking\Http\PublicController;
use Illuminate\Support\Facades\Route;

// Stores and couriers call this. The token names the account and the signature proves the sender.
Route::post('hooks/{token}', ReceiveWebhook::class)->where('token', '[a-z0-9]{20,80}');

Route::middleware('signed')->group(function () {
    Route::get('files/{tenant}/{id}', [FileController::class, 'show'])->name('files.show')->whereUuid(['tenant', 'id']);
    Route::get('files/{tenant}/reports/{id}', [FileController::class, 'showReport'])->name('files.report')->whereUuid(['tenant', 'id']);
});

Route::get('public/track/{token}', [PublicController::class, 'show'])->middleware('throttle:60,1');
Route::post('public/track/{token}/ask', [PublicController::class, 'ask'])->middleware('throttle:6,1');
Route::get('/', fn () => response()->json(['name' => 'Auxoraship API', 'version' => 'v1']));
