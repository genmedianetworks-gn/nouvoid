<?php

use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\MeController;
use App\Modules\Identity\Http\AuthController;
use App\Modules\Membership\Http\MotorcycleController;
use App\Modules\Membership\Http\ProfileController;
use App\Modules\Organization\Http\OrganizationController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->middleware('throttle:60,1');

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::middleware('throttle:public')->group(function () {
    Route::get('/organizations', [OrganizationController::class, 'index']);
    Route::get('/organizations/{organization}', [OrganizationController::class, 'show'])
        ->where('organization', '[0-9]{1,18}');
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/me', MeController::class);
    Route::get('/me/profile', [ProfileController::class, 'show']);
    Route::patch('/me/profile', [ProfileController::class, 'update']);
    Route::get('/me/motorcycles', [MotorcycleController::class, 'index']);
    Route::post('/me/motorcycles', [MotorcycleController::class, 'store']);
    Route::patch('/me/motorcycles/{motorcycle}', [MotorcycleController::class, 'update'])
        ->where('motorcycle', '[0-9]{1,18}');
    Route::delete('/me/motorcycles/{motorcycle}', [MotorcycleController::class, 'destroy'])
        ->where('motorcycle', '[0-9]{1,18}');
});
