<?php

use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\MeController;
use App\Modules\Finance\Http\InvoiceController;
use App\Modules\Finance\Http\PaymentController;
use App\Modules\Governance\Http\BoardController;
use App\Modules\Governance\Http\MyPermissionsController;
use App\Modules\Governance\Http\PositionController;
use App\Modules\Governance\Http\RoleController;
use App\Modules\Governance\Http\TermController;
use App\Modules\Identity\Http\AuthController;
use App\Modules\Membership\Http\MotorcycleController;
use App\Modules\Membership\Http\ProfileController;
use App\Modules\Organization\Http\OrganizationController;
use App\Modules\Organization\Http\OrganizationStatusController;
use App\Modules\Organization\Http\OrgUnitController;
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

    // Kepengurusan. Organisasi selalu diambil dari alamat atau dari objeknya, bukan dari isi kiriman.
    Route::get('/me/permissions', MyPermissionsController::class);
    Route::get('/roles', [RoleController::class, 'index']);

    Route::prefix('organizations/{organization}')->group(function () {
        Route::get('/status', OrganizationStatusController::class);
        Route::get('/units', [OrgUnitController::class, 'index']);
        Route::post('/units', [OrgUnitController::class, 'store']);
        Route::get('/terms', [TermController::class, 'index']);
        Route::post('/terms', [TermController::class, 'store']);
        Route::get('/positions', [PositionController::class, 'index']);
        Route::post('/positions', [PositionController::class, 'store']);
        Route::get('/board', [BoardController::class, 'show']);
        Route::post('/head', [BoardController::class, 'head']);
    });

    Route::patch('/units/{unit}', [OrgUnitController::class, 'update']);
    Route::patch('/positions/{position}', [PositionController::class, 'update']);
    Route::patch('/terms/{term}', [TermController::class, 'update']);
    Route::post('/terms/{term}/activate', [TermController::class, 'activate']);
    Route::post('/terms/{term}/close', [TermController::class, 'close']);
    Route::post('/terms/{term}/assignments', [BoardController::class, 'assign']);
    Route::post('/assignments/{assignment}/end', [BoardController::class, 'end']);

    // Tagihan dan pembayaran. Penerima dan pemverifikasi selalu dibaca dari invoice.
    Route::get('/me/invoices', [InvoiceController::class, 'mine']);
    Route::get('/invoices/{invoice}', [InvoiceController::class, 'show']);
    Route::post('/invoices/{invoice}/payments', [PaymentController::class, 'store'])->middleware('throttle:uploads');
    Route::get('/payments/pending', [PaymentController::class, 'pending']);
    Route::get('/payments/{payment}/proof-url', [PaymentController::class, 'proofUrl']);
    Route::post('/payments/{payment}/verify', [PaymentController::class, 'verify']);
    Route::post('/payments/{payment}/reject', [PaymentController::class, 'reject']);
});
