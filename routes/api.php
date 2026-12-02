<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\MonitorController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Route::get('/user', function (Request $request) {
//     return $request->user();
// })->middleware('auth:sanctum');

Route::prefix('v1')->group(function () {

    // Public endpoints
    Route::get('/health', [HealthController::class, 'index']);

    Route::middleware('throttle:15,1')->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
        Route::post('/login', [AuthController::class, 'login']);
    });

    // Protected endpoints
    Route::middleware(['auth:sanctum', 'throttle:60,1'])->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/logout-all', [AuthController::class, 'logoutAll']);

        Route::get('/monitors', [MonitorController::class, 'index']);
        Route::post('/monitors', [MonitorController::class, 'store']);
        Route::get('/monitors/statistics', [MonitorController::class, 'statistics']);
        Route::get('/monitors/{monitor}', [MonitorController::class, 'show']);
        Route::patch('/monitors/{monitor}', [MonitorController::class, 'update']);
        Route::delete('/monitors/{monitor}', [MonitorController::class, 'destroy']);
        Route::patch('/monitors/{monitor}/pause', [MonitorController::class, 'pause']);
        Route::patch('/monitors/{monitor}/resume', [MonitorController::class, 'resume']);
    });
});
