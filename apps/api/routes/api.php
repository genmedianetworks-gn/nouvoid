<?php

use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\MeController;
use App\Modules\Finance\Dues\Http\DuesController;
use App\Modules\Finance\Dues\Http\MyDuesController;
use App\Modules\Finance\Dues\RequireUnlockedMember;
use App\Modules\Finance\Http\CashController;
use App\Modules\Finance\Http\ExpenseController;
use App\Modules\Finance\Http\InvoiceController;
use App\Modules\Finance\Http\PaymentController;
use App\Modules\Finance\Http\ReversalController;
use App\Modules\Governance\Http\BoardController;
use App\Modules\Governance\Http\MyPermissionsController;
use App\Modules\Governance\Http\PositionController;
use App\Modules\Governance\Http\RoleController;
use App\Modules\Governance\Http\TermController;
use App\Modules\Identity\Http\AuthController;
use App\Modules\Membership\Http\ChapterRegistrationController;
use App\Modules\Membership\Http\MemberDirectoryController;
use App\Modules\Membership\Http\MemberRegistrationController;
use App\Modules\Membership\Http\MotorcycleController;
use App\Modules\Membership\Http\ProfileController;
use App\Modules\Membership\Http\RegistrationOptionsController;
use App\Modules\Organization\Http\OrganizationController;
use App\Modules\Organization\Http\OrganizationStatusController;
use App\Modules\Organization\Http\OrgUnitController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->middleware('throttle:60,1');

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::middleware('throttle:public')->group(function () {
    Route::get('/membership/registration-options', RegistrationOptionsController::class);
    Route::get('/organizations', [OrganizationController::class, 'index']);
    Route::get('/organizations/{organization}', [OrganizationController::class, 'show'])
        ->where('organization', '[0-9]{1,18}');
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/me', MeController::class);
    Route::get('/me/profile', [ProfileController::class, 'show']);
    Route::patch('/me/profile', [ProfileController::class, 'update'])->middleware(RequireUnlockedMember::class);
    Route::get('/me/motorcycles', [MotorcycleController::class, 'index']);
    Route::post('/me/motorcycles', [MotorcycleController::class, 'store'])->middleware(RequireUnlockedMember::class);
    Route::patch('/me/motorcycles/{motorcycle}', [MotorcycleController::class, 'update'])->middleware(RequireUnlockedMember::class)
        ->where('motorcycle', '[0-9]{1,18}');
    Route::delete('/me/motorcycles/{motorcycle}', [MotorcycleController::class, 'destroy'])->middleware(RequireUnlockedMember::class)
        ->where('motorcycle', '[0-9]{1,18}');

    // Registrasi member dan chapter. Organisasi penerima dan pemeriksa selalu dibaca dari objeknya.
    Route::get('/me/member-registrations', [MemberRegistrationController::class, 'mine']);
    Route::post('/me/member-registrations', [MemberRegistrationController::class, 'store'])->middleware('throttle:registrations');
    Route::get('/organizations/{organization}/member-registrations', [MemberRegistrationController::class, 'queue']);
    Route::get('/member-registrations/{memberRegistration}', [MemberRegistrationController::class, 'show']);
    Route::post('/member-registrations/{memberRegistration}/approve', [MemberRegistrationController::class, 'approve']);
    Route::post('/member-registrations/{memberRegistration}/reject', [MemberRegistrationController::class, 'reject']);
    Route::post('/member-registrations/{memberRegistration}/cancel', [MemberRegistrationController::class, 'cancel']);
    Route::get('/me/chapter-registrations', [ChapterRegistrationController::class, 'mine']);
    Route::post('/me/chapter-registrations', [ChapterRegistrationController::class, 'store'])->middleware('throttle:registrations');
    Route::get('/chapter-registrations', [ChapterRegistrationController::class, 'index']);
    Route::get('/chapter-registrations/{chapterRegistration}', [ChapterRegistrationController::class, 'show']);
    Route::post('/chapter-registrations/{chapterRegistration}/screen', [ChapterRegistrationController::class, 'screen']);
    Route::post('/chapter-registrations/{chapterRegistration}/moderate', [ChapterRegistrationController::class, 'moderate']);
    Route::post('/chapter-registrations/{chapterRegistration}/approve', [ChapterRegistrationController::class, 'approve']);
    Route::post('/chapter-registrations/{chapterRegistration}/cancel', [ChapterRegistrationController::class, 'cancel']);
    Route::get('/organizations/{organization}/members', [MemberDirectoryController::class, 'index']);

    // Iuran dan perpanjangan. Cakupan diturunkan dari penugasan dan keanggotaan.
    Route::get('/me/membership', [MyDuesController::class, 'membership']);
    Route::get('/me/dues', [MyDuesController::class, 'dues']);
    Route::post('/me/privater-renewals', [MyDuesController::class, 'renew'])->middleware('throttle:registrations');
    Route::get('/dues/chapter-subscriptions', [DuesController::class, 'chapters']);
    Route::get('/dues/regional', [DuesController::class, 'regionals']);
    Route::get('/organizations/{organization}/membership-renewals', [DuesController::class, 'renewals']);
    Route::post('/dues/generate', [DuesController::class, 'generate']);
    Route::post('/dues/chapter-subscriptions/{due}/waive', [DuesController::class, 'waiveChapter']);
    Route::post('/dues/regional/{due}/waive', [DuesController::class, 'waiveRegional']);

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

    // Buku kas, pengeluaran, dan pembalikan. Organisasi selalu dari alamat atau objeknya.
    Route::get('/me/finance', [CashController::class, 'mine']);
    Route::get('/me/approvals', [ExpenseController::class, 'queue']);
    Route::get('/organizations/{organization}/accounts', [CashController::class, 'accounts']);
    Route::get('/accounts/{account}/ledger', [CashController::class, 'ledger']);
    Route::post('/organizations/{organization}/transfers', [CashController::class, 'transfer']);

    Route::get('/organizations/{organization}/expenses', [ExpenseController::class, 'index']);
    Route::post('/organizations/{organization}/expenses', [ExpenseController::class, 'store']);
    Route::get('/expenses/{expense}', [ExpenseController::class, 'show']);
    Route::post('/expenses/{expense}/votes', [ExpenseController::class, 'vote']);
    Route::post('/expenses/{expense}/approvals/{approval}/excuse', [ExpenseController::class, 'excuse']);
    Route::post('/expenses/{expense}/cancel', [ExpenseController::class, 'cancel']);
    Route::post('/expenses/{expense}/pay', [ExpenseController::class, 'pay']);

    Route::post('/ledger-entries/{entry}/reversals', [ReversalController::class, 'store']);
    Route::get('/organizations/{organization}/reversals', [ReversalController::class, 'index']);
    Route::get('/reversals/{reversal}', [ReversalController::class, 'show']);
    Route::post('/reversals/{reversal}/votes', [ReversalController::class, 'vote']);
    Route::post('/reversals/{reversal}/approvals/{approval}/excuse', [ReversalController::class, 'excuse']);
    Route::post('/reversals/{reversal}/cancel', [ReversalController::class, 'cancel']);
    Route::post('/reversals/{reversal}/record', [ReversalController::class, 'record']);
});
