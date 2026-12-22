<?php

declare(strict_types=1);

use App\Http\Controllers\SyncController;
use App\Http\Middleware\ApiTokenMiddleware;
use Illuminate\Support\Facades\Route;

Route::middleware(['throttle:60,1', ApiTokenMiddleware::class])->group(function (): void {
    Route::post('/sync/push', [SyncController::class, 'push'])->name('sync.push');
    Route::get('/sync/pull',  [SyncController::class, 'pull'])->name('sync.pull');
});
