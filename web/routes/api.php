<?php

use App\Http\Controllers\Api\LotteryController;
use App\Http\Controllers\Demo\DemoController;
use App\Http\Middleware\EnsureDemoMode;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => ['ok' => true]);

Route::middleware('throttle:240,1')->group(function () {
    Route::get('/lottery', [LotteryController::class, 'state']);
    Route::get('/rounds', [LotteryController::class, 'rounds']);
    Route::get('/rounds/{number}', [LotteryController::class, 'round'])->whereNumber('number');
    Route::get('/leaderboard', [LotteryController::class, 'leaderboard']);
    Route::get('/players/{address}', [LotteryController::class, 'player']);
});

// Local demo only.
Route::prefix('demo')->middleware(EnsureDemoMode::class)->group(function () {
    Route::get('/players', [DemoController::class, 'players']);
    Route::post('/players/{address}/claim-tickets', [DemoController::class, 'claimTickets']);
    Route::post('/players/{address}/collect', [DemoController::class, 'collectPrizes']);
    Route::post('/players/{address}/buy', [DemoController::class, 'buy']);
    Route::post('/time', [DemoController::class, 'timeTravel']);
});
