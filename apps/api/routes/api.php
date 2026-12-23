<?php

use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Middleware\BlockPendingDeletion;
use App\Http\Middleware\HumanForm;
use App\Modules\Commerce\Http\CatalogController;
use App\Modules\Commerce\Http\OrderController;
use App\Modules\Commerce\Http\SellerController;
use App\Modules\Commerce\Models\OrderRefund;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\ShippingRate;
use App\Modules\Community\Http\ForumCategoryController;
use App\Modules\Community\Http\ListingController;
use App\Modules\Community\Http\PublicForumController;
use App\Modules\Community\Http\ThreadController;
use App\Modules\Content\Http\MediaController;
use App\Modules\Events\Http\AttendanceController;
use App\Modules\Events\Http\EventCashController;
use App\Modules\Events\Http\EventController;
use App\Modules\Events\Http\EventFundController;
use App\Modules\Events\Http\EventReportController;
use App\Modules\Events\Http\PackageController;
use App\Modules\Events\Http\PrizeController;
use App\Modules\Events\Http\SponsorshipController;
use App\Modules\Events\Http\TicketController;
use App\Modules\Events\Models\EventBudgetLine;
use App\Modules\Events\Models\EventCommittee;
use App\Modules\Events\Models\EventPaidRequest;
use App\Modules\Events\Models\EventRefund;
use App\Modules\Events\Models\EventRegistration;
use App\Modules\Events\Models\OrgReport;
use App\Modules\Events\Models\Sponsorship;
use App\Modules\Events\Models\SponsorshipAgreement;
use App\Modules\Events\Models\SponsorshipDeliverable;
use App\Modules\Events\Models\SponsorshipPublicProof;
use App\Modules\Events\Models\SponsorshipTier;
use App\Modules\Events\Models\TicketType;
use App\Modules\Finance\Dues\Http\DuesController;
use App\Modules\Finance\Dues\Http\MyDuesController;
use App\Modules\Finance\Dues\RequireUnlockedMember;
use App\Modules\Finance\Http\CashController;
use App\Modules\Finance\Http\ExpenseController;
use App\Modules\Finance\Http\InvoiceController;
use App\Modules\Finance\Http\PaymentController;
use App\Modules\Finance\Http\ReceiptController;
use App\Modules\Finance\Http\ReversalController;
use App\Modules\Finance\Models\CashIncome;
use App\Modules\Finance\Models\CashReceipt;
use App\Modules\Governance\Elections\Http\ElectionController;
use App\Modules\Governance\Elections\Models\Candidate;
use App\Modules\Governance\Http\BoardController;
use App\Modules\Governance\Http\DecisionController;
use App\Modules\Governance\Http\HeadClaimController;
use App\Modules\Governance\Http\MyPermissionsController;
use App\Modules\Governance\Http\PositionController;
use App\Modules\Governance\Http\RoleController;
use App\Modules\Governance\Http\TermController;
use App\Modules\Identity\Http\AccountController;
use App\Modules\Identity\Http\AccountDeletionController;
use App\Modules\Identity\Http\AuthController;
use App\Modules\Membership\Http\ChapterRegistrationController;
use App\Modules\Membership\Http\MemberDirectoryController;
use App\Modules\Membership\Http\MemberRegistrationController;
use App\Modules\Membership\Http\MotorcycleController;
use App\Modules\Membership\Http\ProfileController;
use App\Modules\Membership\Http\RegistrationOptionsController;
use App\Modules\Moderation\Http\BlockController;
use App\Modules\Moderation\Http\ContentModerationController;
use App\Modules\Moderation\Http\ReportController;
use App\Modules\Moderation\Http\RestrictionController;
use App\Modules\Moderation\Http\RulesController;
use App\Modules\Organization\Http\DocumentController;
use App\Modules\Organization\Http\OrganizationController;
use App\Modules\Organization\Http\OrganizationStatusController;
use App\Modules\Organization\Http\OrgUnitController;
use App\Modules\Organization\Reports\Http\OrgReportController;
use App\Modules\Partners\Http\DirectoryController;
use App\Modules\Partners\Http\MemberController;
use App\Modules\Partners\Http\OwnerController;
use App\Modules\Partners\Http\StaffController;
use Illuminate\Support\Facades\Route;

Route::model('variant', ProductVariant::class);
Route::model('shippingRate', ShippingRate::class);
Route::model('orderRefund', OrderRefund::class);
Route::model('committee', EventCommittee::class);
Route::model('budgetLine', EventBudgetLine::class);
Route::model('registration', EventRegistration::class);
Route::model('tier', SponsorshipTier::class);
Route::model('sponsorship', Sponsorship::class);
Route::model('agreement', SponsorshipAgreement::class);
Route::model('deliverable', SponsorshipDeliverable::class);
Route::model('publicProof', SponsorshipPublicProof::class);
Route::model('paidRequest', EventPaidRequest::class);
Route::model('eventRefund', EventRefund::class);
Route::model('ticketType', TicketType::class);
Route::model('orgReport', OrgReport::class);
Route::model('receipt', CashReceipt::class);
Route::model('income', CashIncome::class);
Route::model('candidate', Candidate::class);

Route::get('/health', HealthController::class)->middleware('throttle:60,1');

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

// Akun publik. Batas per IP dan per email; kode dibatasi lagi di layanan.
Route::middleware('throttle:account')->group(function () {
    Route::post('/auth/register', [AccountController::class, 'register'])->middleware(HumanForm::class);
    Route::post('/auth/verify-email', [AccountController::class, 'verify']);
    Route::post('/auth/forgot-password', [AccountController::class, 'forgot']);
    Route::post('/auth/reset-password', [AccountController::class, 'reset']);
});

Route::middleware('throttle:public')->group(function () {
    // Hanya kategori forum berstatus publik.
    Route::get('/public/forum/categories', [PublicForumController::class, 'categories']);
    Route::get('/public/forum/categories/{category}/threads', [PublicForumController::class, 'threads'])->whereNumber('category');
    Route::get('/public/forum/threads/{thread}', [PublicForumController::class, 'thread']);
    Route::get('/membership/registration-options', RegistrationOptionsController::class);
    Route::get('/organizations', [OrganizationController::class, 'index']);
    Route::get('/organizations/{organization}', [OrganizationController::class, 'show'])
        ->where('organization', '[0-9]{1,18}');
});

// Dokumen organisasi: tamu hanya melihat yang publik; akun yang masuk sesuai visibilitas.
Route::middleware('throttle:public')->group(function () {
    Route::get('/public/documents', [DocumentController::class, 'index']);
    Route::get('/documents/{document}/url', [DocumentController::class, 'url'])->whereNumber('document');
});

Route::middleware(['auth:sanctum', BlockPendingDeletion::class])->group(function () {
    Route::get('/me/deletion', [AccountDeletionController::class, 'show']);
    Route::post('/me/deletion/code', [AccountDeletionController::class, 'code'])->middleware('throttle:password');
    Route::post('/me/deletion', [AccountDeletionController::class, 'store'])->middleware('throttle:password');
    Route::delete('/me/deletion', [AccountDeletionController::class, 'destroy']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::post('/auth/logout-all', [AuthController::class, 'logoutAll'])->middleware('throttle:password');
    Route::post('/auth/change-password', [AuthController::class, 'changePassword'])->middleware('throttle:password');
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
        Route::post('/head-claims', [HeadClaimController::class, 'store'])->middleware('throttle:registrations');
        Route::get('/documents', [DocumentController::class, 'index']);
        Route::post('/documents', [DocumentController::class, 'store'])->middleware('throttle:uploads');
        Route::post('/decisions', [DecisionController::class, 'store'])->middleware('throttle:uploads');
    });

    Route::delete('/units/{unit}', [OrgUnitController::class, 'destroy']);
    Route::delete('/positions/{position}', [PositionController::class, 'destroy']);
    Route::delete('/terms/{term}', [TermController::class, 'destroy']);
    Route::post('/assignments/{assignment}/replace', [BoardController::class, 'replace']);

    // Munas dan musda. Siapa melihat dan bertindak diperiksa di aksinya.
    Route::get('/elections', [ElectionController::class, 'index']);
    Route::get('/organizations/{organization}/elections', [ElectionController::class, 'organizationIndex']);
    Route::post('/organizations/{organization}/elections', [ElectionController::class, 'store']);
    Route::get('/elections/{election}', [ElectionController::class, 'show']);
    Route::patch('/elections/{election}', [ElectionController::class, 'update']);
    Route::delete('/elections/{election}', [ElectionController::class, 'destroy']);
    Route::post('/elections/{election}/committee', [ElectionController::class, 'committee']);
    Route::post('/elections/{election}/open-registration', [ElectionController::class, 'openRegistration']);
    Route::get('/elections/{election}/candidates', [ElectionController::class, 'candidates']);
    Route::post('/elections/{election}/candidates', [ElectionController::class, 'nominate']);
    Route::post('/candidates/{candidate}/consent', [ElectionController::class, 'consent']);
    Route::post('/candidates/{candidate}/screen', [ElectionController::class, 'screen']);
    Route::get('/elections/{election}/handovers', [ElectionController::class, 'handovers']);
    Route::post('/elections/{election}/handovers', [ElectionController::class, 'handover']);
    Route::post('/elections/{election}/open-voting', [ElectionController::class, 'openVoting']);
    Route::get('/elections/{election}/voters', [ElectionController::class, 'voters']);
    Route::post('/elections/{election}/votes', [ElectionController::class, 'vote'])->middleware('throttle:30,1');
    Route::post('/elections/{election}/close-voting', [ElectionController::class, 'closeVoting']);
    Route::get('/elections/{election}/results', [ElectionController::class, 'results']);
    Route::post('/elections/{election}/consensus', [ElectionController::class, 'consensus']);
    Route::post('/elections/{election}/follow-up', [ElectionController::class, 'followUp']);
    Route::post('/elections/{election}/finalize', [ElectionController::class, 'finalize']);
    Route::post('/elections/{election}/ratify', [ElectionController::class, 'ratify']);
    Route::post('/elections/{election}/resume', [ElectionController::class, 'resume']);

    // Pengakuan ketua chapter, dokumen organisasi, keputusan, dan banding.
    Route::get('/head-claims', [HeadClaimController::class, 'index']);
    Route::post('/head-claims/{claim}/screen', [HeadClaimController::class, 'screen']);
    Route::post('/head-claims/{claim}/moderate', [HeadClaimController::class, 'moderate']);
    Route::post('/head-claims/{claim}/cancel', [HeadClaimController::class, 'cancel']);
    Route::get('/head-claims/{claim}/evidence-url', [HeadClaimController::class, 'evidence']);
    Route::patch('/documents/{document}', [DocumentController::class, 'update']);
    Route::post('/documents/{document}/publish', [DocumentController::class, 'publish']);
    Route::get('/decisions', [DecisionController::class, 'index']);
    Route::get('/decisions/{decision}', [DecisionController::class, 'show']);
    Route::get('/decisions/{decision}/evidence-url', [DecisionController::class, 'evidence']);
    Route::post('/decisions/{decision}/appeals', [DecisionController::class, 'appeal']);
    Route::get('/me/appeals', [DecisionController::class, 'mine']);
    Route::get('/appeals', [DecisionController::class, 'queue']);
    Route::post('/appeals/{appeal}/decide', [DecisionController::class, 'decide']);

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
    Route::post('/payments/{payment}/verify', [PaymentController::class, 'verify'])->middleware('throttle:money');
    Route::post('/payments/{payment}/reject', [PaymentController::class, 'reject'])->middleware('throttle:money');

    // Buku kas, pengeluaran, dan pembalikan. Organisasi selalu dari alamat atau objeknya.
    Route::get('/me/finance', [CashController::class, 'mine']);
    Route::get('/me/approvals', [ExpenseController::class, 'queue']);
    Route::get('/organizations/{organization}/accounts', [CashController::class, 'accounts']);
    Route::get('/accounts/{account}/ledger', [CashController::class, 'ledger']);
    Route::post('/organizations/{organization}/transfers', [CashController::class, 'transfer'])->middleware('throttle:money');

    Route::get('/organizations/{organization}/expenses', [ExpenseController::class, 'index']);
    Route::post('/organizations/{organization}/expenses', [ExpenseController::class, 'store']);
    Route::get('/expenses/{expense}', [ExpenseController::class, 'show']);
    Route::post('/expenses/{expense}/votes', [ExpenseController::class, 'vote'])->middleware('throttle:money');
    Route::post('/expenses/{expense}/approvals/{approval}/excuse', [ExpenseController::class, 'excuse']);
    Route::post('/expenses/{expense}/cancel', [ExpenseController::class, 'cancel']);
    Route::post('/expenses/{expense}/pay', [ExpenseController::class, 'pay'])->middleware('throttle:money');

    Route::post('/ledger-entries/{entry}/reversals', [ReversalController::class, 'store'])->middleware('throttle:money');
    Route::get('/organizations/{organization}/reversals', [ReversalController::class, 'index']);
    Route::get('/reversals/{reversal}', [ReversalController::class, 'show']);
    Route::post('/reversals/{reversal}/votes', [ReversalController::class, 'vote'])->middleware('throttle:money');
    Route::post('/reversals/{reversal}/approvals/{approval}/excuse', [ReversalController::class, 'excuse']);
    Route::post('/reversals/{reversal}/cancel', [ReversalController::class, 'cancel']);
    Route::post('/reversals/{reversal}/record', [ReversalController::class, 'record'])->middleware('throttle:money');

    // Forum, listing, media, dan moderasi. Penulis, organisasi, dan moderator diturunkan server.
    Route::get('/forum/categories', [ForumCategoryController::class, 'index']);
    Route::post('/organizations/{organization}/forum-categories', [ForumCategoryController::class, 'store']);
    Route::patch('/forum-categories/{forumCategory}', [ForumCategoryController::class, 'update']);
    Route::get('/forum/categories/{forumCategory}/threads', [ThreadController::class, 'index']);
    Route::get('/forum/threads/{thread}', [ThreadController::class, 'show']);
    Route::get('/listings', [ListingController::class, 'index']);
    Route::get('/listings/{listing}', [ListingController::class, 'show']);
    Route::get('/me/listings', [ListingController::class, 'mine']);
    Route::get('/community/rules', [RulesController::class, 'show']);
    Route::post('/community/rules/accept', [RulesController::class, 'accept']);
    Route::get('/me/reports', [ReportController::class, 'mine']);
    Route::get('/me/blocks', [BlockController::class, 'index']);
    Route::put('/me/blocks/{member}', [BlockController::class, 'store'])->whereNumber('member');
    Route::delete('/me/blocks/{member}', [BlockController::class, 'destroy'])->whereNumber('member');
    Route::post('/media', [MediaController::class, 'store'])->middleware('throttle:media');

    Route::middleware('throttle:community')->group(function () {
        Route::post('/forum/categories/{forumCategory}/threads', [ThreadController::class, 'store']);
        Route::post('/forum/threads/{thread}/posts', [ThreadController::class, 'reply']);
        Route::match(['put', 'delete'], '/forum/threads/{thread}/reaction', [ThreadController::class, 'reactThread']);
        Route::match(['put', 'delete'], '/forum/posts/{post}/reaction', [ThreadController::class, 'reactPost']);
        Route::post('/listings', [ListingController::class, 'store']);
        Route::patch('/listings/{listing}', [ListingController::class, 'update']);
        Route::post('/listings/{listing}/sold', [ListingController::class, 'sold']);
        Route::post('/listings/{listing}/close', [ListingController::class, 'close']);
        Route::post('/listings/{listing}/renew', [ListingController::class, 'renew']);
        Route::post('/reports', [ReportController::class, 'store']);
    });

    Route::post('/forum/threads/{thread}/lock', [ContentModerationController::class, 'lock']);
    Route::post('/forum/threads/{thread}/unlock', [ContentModerationController::class, 'unlock']);
    Route::post('/forum/threads/{thread}/hide', [ContentModerationController::class, 'hideThread']);
    Route::post('/forum/threads/{thread}/unhide', [ContentModerationController::class, 'unhideThread']);
    Route::post('/forum/posts/{post}/hide', [ContentModerationController::class, 'hidePost']);
    Route::post('/forum/posts/{post}/unhide', [ContentModerationController::class, 'unhidePost']);
    Route::post('/listings/{listing}/hide', [ContentModerationController::class, 'hideListing']);
    Route::post('/listings/{listing}/unhide', [ContentModerationController::class, 'unhideListing']);
    Route::get('/moderation/reports', [ReportController::class, 'queue']);
    Route::get('/moderation/reports/{report}', [ReportController::class, 'show'])->whereNumber('report');
    Route::post('/moderation/reports/{report}/review', [ReportController::class, 'review'])->whereNumber('report');
    Route::post('/moderation/reports/{report}/resolve', [ReportController::class, 'resolve'])->whereNumber('report');
    Route::post('/moderation/violations/{violation}/revoke', [RestrictionController::class, 'revokeViolation']);
    Route::post('/moderation/restrictions', [RestrictionController::class, 'store']);
    Route::post('/moderation/restrictions/{restriction}/lift', [RestrictionController::class, 'lift']);
});

// Mitra: bagian publik.
Route::middleware('throttle:public')->group(function () {
    Route::get('/partner-packages', [DirectoryController::class, 'packages']);
    Route::get('/partners', [DirectoryController::class, 'index']);
    Route::get('/partners/{partner}', [DirectoryController::class, 'show']);
    Route::get('/partners/{partner}/reviews', [DirectoryController::class, 'reviews']);
    Route::get('/placements/banners', [DirectoryController::class, 'banners']);
});

// Mitra: pemilik, anggota, dan pemeriksa. Organisasi, harga, dan prorata selalu dihitung server.
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/partner-regions', [OwnerController::class, 'regions']);
    Route::get('/me/partners', [OwnerController::class, 'index']);
    Route::get('/me/partners/{partner}', [OwnerController::class, 'show']);
    Route::get('/me/partners/{partner}/upgrade-quote', [OwnerController::class, 'quote']);
    Route::get('/me/partners/{partner}/stats', [OwnerController::class, 'stats']);
    Route::get('/me/inquiries', [MemberController::class, 'inquiries']);
    Route::get('/inquiries/{inquiry}/messages', [MemberController::class, 'messages']);
    Route::get('/vouchers', [MemberController::class, 'vouchers']);

    Route::middleware('throttle:community')->group(function () {
        Route::post('/me/partners', [OwnerController::class, 'store']);
        Route::patch('/me/partners/{partner}', [OwnerController::class, 'update']);
        Route::post('/me/partners/{partner}/subscriptions', [OwnerController::class, 'subscribe']);
        Route::post('/me/partners/{partner}/renew', [OwnerController::class, 'subscribe']);
        Route::post('/me/partners/{partner}/upgrade', [OwnerController::class, 'upgrade']);
        Route::post('/me/partners/{partner}/cancel', [OwnerController::class, 'cancel']);
        Route::post('/me/partners/{partner}/pins', [OwnerController::class, 'pin']);
        Route::post('/me/partners/{partner}/banners', [OwnerController::class, 'banner']);
        Route::post('/me/partners/{partner}/placement-purchases', [OwnerController::class, 'purchase']);
        Route::post('/me/partners/{partner}/vouchers', [OwnerController::class, 'voucher']);
        Route::post('/me/partners/{partner}/listings', [OwnerController::class, 'listing']);
        Route::post('/me/partners/{partner}/showcases', [OwnerController::class, 'showcase']);
        Route::post('/me/partners/{partner}/guarantee-claims', [OwnerController::class, 'claim']);
        Route::post('/me/partners/{partner}/rating-appeals', [OwnerController::class, 'appeal']);
        Route::post('/partners/{partner}/reviews', [MemberController::class, 'review']);
        Route::post('/partner-reviews/{partnerReview}/reply', [MemberController::class, 'reply']);
        Route::post('/partners/{partner}/whatsapp-click', [MemberController::class, 'whatsapp']);
        Route::post('/partners/{partner}/leads', [MemberController::class, 'lead']);
        Route::post('/partners/{partner}/inquiries', [MemberController::class, 'ask']);
        Route::post('/inquiries/{inquiry}/messages', [MemberController::class, 'send']);
        Route::post('/vouchers/{voucher}/claim', [MemberController::class, 'claim']);
    });
    Route::middleware('throttle:media')->group(function () {
        Route::post('/me/partners/{partner}/documents', [OwnerController::class, 'document']);
        Route::post('/me/partners/{partner}/highlights', [OwnerController::class, 'highlight']);
    });

    Route::get('/partner-review-queue', [StaffController::class, 'queue']);
    Route::post('/partners/{partner}/approve', [StaffController::class, 'approve']);
    Route::post('/partners/{partner}/reject', [StaffController::class, 'reject']);
    Route::post('/partners/{partner}/regional-input', [StaffController::class, 'regionalInput']);
    Route::post('/partners/{partner}/revoke', [StaffController::class, 'revoke']);
    Route::post('/partners/{partner}/connected-members', [StaffController::class, 'connect']);
    Route::post('/partners/{partner}/archive-listings', [StaffController::class, 'archiveListings']);
    Route::post('/partners/{partner}/benefit-usage', [StaffController::class, 'benefitUsage']);
    Route::post('/partner-placements/{placement}/{decision}', [StaffController::class, 'decidePlacement'])->whereIn('decision', ['approve', 'reject']);
    Route::post('/partner-vouchers/{voucher}/{decision}', [StaffController::class, 'decideVoucher'])->whereIn('decision', ['approve', 'reject']);
    Route::post('/guarantee-claims/{claim}/decide', [StaffController::class, 'decideClaim']);
    Route::post('/guarantee-claims/{claim}/record-refund', [StaffController::class, 'recordRefund'])->middleware('throttle:money');
    Route::post('/rating-downgrades/{downgrade}/decide', [StaffController::class, 'decideDowngrade']);
    Route::put('/forum-categories/{forumCategory}/partner-relevance', [StaffController::class, 'relevance']);
});

// Event: bagian publik. Daftar hadir gratis tidak butuh akun.
Route::middleware('throttle:public')->group(function () {
    Route::get('/events', [EventController::class, 'index']);
    Route::get('/events/{event}', [EventController::class, 'show']);
    Route::get('/events/{event}/reports', [EventReportController::class, 'versions']);
    Route::get('/event-reports', [EventReportController::class, 'index']);
    Route::get('/event-reports/{orgReport}', [EventReportController::class, 'show']);
    Route::get('/public/event-registrations/{registration}', [AttendanceController::class, 'showGuest']);
});
Route::middleware('throttle:rsvp')->group(function () {
    Route::post('/public/events/{event}/registrations', [AttendanceController::class, 'registerGuest'])->middleware(HumanForm::class);
    Route::delete('/public/event-registrations/{registration}', [AttendanceController::class, 'cancelGuest']);
});

// Event: penyelenggara, panitia, dan anggota. Peran diturunkan server.
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me/managed-events', [EventController::class, 'managed']);
    Route::get('/me/event-registrations', [AttendanceController::class, 'mine']);
    Route::post('/organizations/{organization}/events', [EventController::class, 'store']);
    Route::patch('/events/{event}', [EventController::class, 'update']);
    Route::post('/events/{event}/open', [EventController::class, 'open']);
    Route::post('/events/{event}/start', [EventController::class, 'start']);
    Route::post('/events/{event}/finish', [EventController::class, 'finish']);
    Route::post('/events/{event}/cancel', [EventController::class, 'cancel']);
    Route::get('/events/{event}/committee', [EventController::class, 'committee']);
    Route::post('/events/{event}/committee', [EventController::class, 'addCommittee']);
    Route::delete('/events/{event}/committee/{committee}', [EventController::class, 'removeCommittee']);
    Route::get('/events/{event}/budget-lines', [EventController::class, 'budget']);
    Route::post('/events/{event}/budget-lines', [EventController::class, 'addBudget']);
    Route::patch('/budget-lines/{budgetLine}', [EventController::class, 'updateBudget']);
    Route::delete('/budget-lines/{budgetLine}', [EventController::class, 'removeBudget']);

    Route::post('/events/{event}/registrations', [AttendanceController::class, 'register'])->middleware('throttle:registrations');
    Route::get('/events/{event}/registrations', [AttendanceController::class, 'index']);
    Route::post('/event-registrations/{registration}/cancel', [AttendanceController::class, 'cancel']);
    Route::post('/events/{event}/check-ins', [AttendanceController::class, 'checkIn'])->middleware('throttle:checkin');

    Route::post('/events/{event}/cash', [EventCashController::class, 'open']);
    Route::get('/events/{event}/cash', [EventCashController::class, 'show']);
    Route::get('/events/{event}/incomes', [EventCashController::class, 'incomes']);
    Route::post('/events/{event}/incomes', [EventCashController::class, 'recordIncome'])->middleware('throttle:money');
    Route::get('/events/{event}/expenses', [EventCashController::class, 'expenses']);
    Route::post('/events/{event}/expenses', [EventCashController::class, 'submitExpense']);
    Route::post('/expenses/{expense}/receipts', [ReceiptController::class, 'expense'])->middleware('throttle:uploads');
    Route::post('/cash-incomes/{income}/receipts', [ReceiptController::class, 'income'])->middleware('throttle:uploads');
    Route::get('/cash-receipts/{receipt}/url', [ReceiptController::class, 'url']);

    Route::post('/events/{event}/reports', [EventReportController::class, 'draft']);
    Route::post('/reports/event/{orgReport}/publish', [EventReportController::class, 'publish']);
});

// Merchandise. Katalog dan laporan terbit boleh dibaca tanpa akun, sesuai visibilitasnya.
Route::middleware('throttle:public')->group(function () {
    Route::get('/products', [CatalogController::class, 'index']);
    Route::get('/products/{product}', [CatalogController::class, 'show']);
    Route::get('/org-reports', [OrgReportController::class, 'index']);
    Route::get('/org-reports/{orgReport}', [OrgReportController::class, 'show']);
    Route::get('/org-reports/{orgReport}/versions', [OrgReportController::class, 'versions']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/organizations/{organization}/products', [CatalogController::class, 'managed']);
    Route::post('/organizations/{organization}/products', [CatalogController::class, 'store']);
    Route::patch('/products/{product}', [CatalogController::class, 'update']);
    Route::delete('/products/{product}', [CatalogController::class, 'destroy']);
    Route::post('/products/{product}/variants', [CatalogController::class, 'addVariant']);
    Route::patch('/variants/{variant}', [CatalogController::class, 'updateVariant']);
    Route::delete('/variants/{variant}', [CatalogController::class, 'destroyVariant']);
    Route::get('/organizations/{organization}/shipping-rates', [SellerController::class, 'rates']);
    Route::post('/organizations/{organization}/shipping-rates', [SellerController::class, 'addRate']);
    Route::patch('/shipping-rates/{shippingRate}', [SellerController::class, 'updateRate']);
    Route::get('/organizations/{organization}/merchandise-cash', [SellerController::class, 'cash']);
    Route::post('/organizations/{organization}/merchandise-cash', [SellerController::class, 'openCash']);

    Route::post('/orders', [OrderController::class, 'store'])->middleware('throttle:registrations');
    Route::get('/me/orders', [OrderController::class, 'mine']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    Route::post('/orders/{order}/cancel', [OrderController::class, 'cancel']);
    Route::post('/orders/{order}/late-payment', [OrderController::class, 'latePayment'])->middleware('throttle:uploads');
    Route::post('/payments/{payment}/confirm-late', [OrderController::class, 'confirmLate'])->middleware('throttle:money');
    Route::get('/organizations/{organization}/orders', [OrderController::class, 'sales']);
    Route::get('/organizations/{organization}/order-refunds', [OrderController::class, 'refunds']);
    Route::post('/order-refunds/{orderRefund}/record', [OrderController::class, 'recordRefund'])->middleware('throttle:money');
    Route::post('/orders/{order}/process', [OrderController::class, 'process']);
    Route::post('/orders/{order}/complete', [OrderController::class, 'complete']);
    Route::post('/orders/{order}/cancel-by-seller', [OrderController::class, 'cancelBySeller']);
    Route::post('/orders/{order}/shipments', [OrderController::class, 'addShipment']);
    Route::patch('/shipments/{shipment}', [OrderController::class, 'updateShipment']);

    Route::post('/organizations/{organization}/org-reports', [OrgReportController::class, 'draft']);
    Route::patch('/org-reports/{orgReport}', [OrgReportController::class, 'update']);
    Route::post('/org-reports/{orgReport}/publish', [OrgReportController::class, 'publish']);
});

// Sponsor dan tiket berbayar. Tingkat sponsor dan jenis tiket tampil publik.
Route::middleware('throttle:public')->group(function () {
    Route::get('/events/{event}/sponsorship-tiers', [SponsorshipController::class, 'tiers']);
    Route::get('/events/{event}/ticket-types', [TicketController::class, 'types']);
    Route::get('/sponsorship-public-proofs/{publicProof}/url', [SponsorshipController::class, 'publicProof']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/events/{event}/sponsorship-tiers', [SponsorshipController::class, 'addTier']);
    Route::patch('/sponsorship-tiers/{tier}', [SponsorshipController::class, 'updateTier']);
    Route::delete('/sponsorship-tiers/{tier}', [SponsorshipController::class, 'deleteTier']);
    Route::get('/events/{event}/sponsorships', [SponsorshipController::class, 'index']);
    Route::post('/events/{event}/sponsorships', [SponsorshipController::class, 'store'])->middleware('throttle:money');
    Route::get('/sponsorships/{sponsorship}', [SponsorshipController::class, 'show']);
    Route::post('/sponsorships/{sponsorship}/agree', [SponsorshipController::class, 'agree']);
    Route::post('/sponsorships/{sponsorship}/cancel', [SponsorshipController::class, 'cancel']);
    Route::post('/sponsorships/{sponsorship}/invoice', [SponsorshipController::class, 'invoice'])->middleware('throttle:money');
    Route::post('/sponsorships/{sponsorship}/receipts', [SponsorshipController::class, 'receive'])->middleware('throttle:uploads');
    Route::post('/sponsorships/{sponsorship}/agreements', [SponsorshipController::class, 'addAgreement'])->middleware('throttle:uploads');
    Route::post('/sponsorships/{sponsorship}/public-proofs', [SponsorshipController::class, 'addPublicProof'])->middleware('throttle:uploads');
    Route::post('/sponsorships/{sponsorship}/sponsor-account', [SponsorshipController::class, 'link'])->middleware('throttle:money');
    Route::post('/sponsorships/{sponsorship}/notified', [SponsorshipController::class, 'notified']);
    Route::get('/sponsorship-agreements/{agreement}/url', [SponsorshipController::class, 'agreementUrl']);
    Route::post('/sponsorship-deliverables/{deliverable}/decide', [SponsorshipController::class, 'decide'])->middleware('throttle:uploads');
    Route::get('/sponsorship-deliverables/{deliverable}/proof-url', [SponsorshipController::class, 'deliverableProof']);
    Route::get('/me/sponsorships', [SponsorshipController::class, 'mine']);
    Route::get('/me/sponsorships/{sponsorship}', [SponsorshipController::class, 'mineShow']);
    Route::get('/sponsor-reports', [SponsorshipController::class, 'report']);

    Route::post('/events/{event}/paid-requests', [TicketController::class, 'submitRequest']);
    Route::get('/paid-requests', [TicketController::class, 'requests']);
    Route::post('/paid-requests/{paidRequest}/withdraw', [TicketController::class, 'withdraw']);
    Route::post('/paid-requests/{paidRequest}/{decision}', [TicketController::class, 'decide'])->whereIn('decision', ['approve', 'reject']);
    Route::post('/events/{event}/mode', [TicketController::class, 'mode']);
    Route::post('/events/{event}/ticket-types', [TicketController::class, 'addType']);
    Route::patch('/ticket-types/{ticketType}', [TicketController::class, 'updateType']);
    Route::post('/ticket-types/{ticketType}/{action}', [TicketController::class, 'sales'])->whereIn('action', ['open', 'close']);
    Route::post('/events/{event}/tickets', [TicketController::class, 'buy'])->middleware('throttle:registrations');
    Route::get('/events/{event}/tickets', [TicketController::class, 'sold']);
    Route::get('/me/tickets', [TicketController::class, 'mine']);
    Route::get('/tickets/{registration}', [TicketController::class, 'show']);
    Route::post('/tickets/{registration}/cancel', [TicketController::class, 'cancel']);
    Route::post('/tickets/{registration}/late-payment', [TicketController::class, 'latePayment'])->middleware('throttle:uploads');

    Route::get('/events/{event}/refunds', [EventFundController::class, 'refunds']);
    Route::post('/event-refunds/{eventRefund}/record', [EventFundController::class, 'record'])->middleware('throttle:money');
    Route::post('/events/{event}/surplus-transfers', [EventFundController::class, 'surplus'])->middleware('throttle:money');
});

/* Paket tiket dan doorprize */
Route::middleware('throttle:public')->get('/events/{event}/prizes', [PrizeController::class, 'index']);

Route::middleware('auth:sanctum')->group(function () {
    Route::patch('/events/{event}/package-settings', [PackageController::class, 'settings']);
    Route::put('/ticket-types/{ticketType}/bundle-items', [PackageController::class, 'items']);
    Route::patch('/tickets/{registration}/goods', [PackageController::class, 'changeSize']);
    Route::post('/tickets/{registration}/goods/hand-over', [PackageController::class, 'handOver']);
    Route::get('/events/{event}/size-recap', [PackageController::class, 'recap']);

    Route::post('/events/{event}/prizes', [PrizeController::class, 'store']);
    Route::patch('/event-prizes/{prize}', [PrizeController::class, 'update']);
    Route::delete('/event-prizes/{prize}', [PrizeController::class, 'destroy']);
    Route::post('/event-prizes/{prize}/void', [PrizeController::class, 'void']);
    Route::post('/event-prizes/{prize}/draws', [PrizeController::class, 'draw'])->middleware('throttle:money');
    Route::post('/prize-draws/{draw}/received', [PrizeController::class, 'received']);
    Route::post('/prize-draws/{draw}/redraw', [PrizeController::class, 'redraw'])->middleware('throttle:money');
    Route::get('/events/{event}/draws', [PrizeController::class, 'history']);
});
