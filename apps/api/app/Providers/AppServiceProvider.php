<?php

namespace App\Providers;

use App\Modules\Commerce\Console\ReleaseExpiredOrders;
use App\Modules\Community\Console\ExpireListings;
use App\Modules\Content\Console\PruneMedia;
use App\Modules\Events\Console\PurgeGuestData;
use App\Modules\Events\Console\ReleaseExpiredTickets;
use App\Modules\Finance\Console\ExpireInvoices;
use App\Modules\Finance\Console\ResolveVoting;
use App\Modules\Finance\Dues\Console\EvaluateArrearsCommand;
use App\Modules\Finance\Dues\Console\GenerateDuesCommand;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Policies\InvoicePolicy;
use App\Modules\Finance\Policies\PaymentPolicy;
use App\Modules\Governance\Console\GrantAdmin;
use App\Modules\Governance\Console\SetNationalTerm;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\ChapterHeadClaim;
use App\Modules\Governance\Models\Decision;
use App\Modules\Governance\Models\Position;
use App\Modules\Governance\Models\Term;
use App\Modules\Governance\Policies\BoardAssignmentPolicy;
use App\Modules\Governance\Policies\DecisionPolicy;
use App\Modules\Governance\Policies\HeadClaimPolicy;
use App\Modules\Governance\Policies\PositionPolicy;
use App\Modules\Governance\Policies\TermPolicy;
use App\Modules\Identity\Console\PruneAccountCodes;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Membership\Models\Motorcycle;
use App\Modules\Membership\Policies\MemberProfilePolicy;
use App\Modules\Membership\Policies\MotorcyclePolicy;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrgUnit;
use App\Modules\Organization\Policies\OrganizationPolicy;
use App\Modules\Organization\Policies\OrgUnitPolicy;
use App\Modules\Partners\Console\ComputeResponseMetrics;
use App\Modules\Partners\Console\EvaluatePartners;
use App\Modules\Partners\Console\EvaluateRatings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(MemberProfile::class, MemberProfilePolicy::class);
        Gate::policy(Motorcycle::class, MotorcyclePolicy::class);
        Gate::policy(Organization::class, OrganizationPolicy::class);
        Gate::policy(OrgUnit::class, OrgUnitPolicy::class);
        Gate::policy(Term::class, TermPolicy::class);
        Gate::policy(Position::class, PositionPolicy::class);
        Gate::policy(BoardAssignment::class, BoardAssignmentPolicy::class);
        Gate::policy(ChapterHeadClaim::class, HeadClaimPolicy::class);
        Gate::policy(Decision::class, DecisionPolicy::class);
        Gate::policy(Invoice::class, InvoicePolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);

        // Id yang bukan angka atau terlalu besar dijawab 404, bukan diteruskan ke database.
        foreach (['organization', 'unit', 'position', 'term', 'assignment', 'invoice', 'payment', 'account', 'expense', 'reversal', 'entry', 'approval', 'due', 'memberRegistration', 'chapterRegistration', 'forumCategory', 'thread', 'post', 'listing', 'violation', 'restriction', 'partner', 'partnerReview', 'placement', 'voucher', 'inquiry', 'claim', 'downgrade', 'event', 'committee', 'budgetLine', 'registration', 'receipt', 'income', 'orgReport', 'product', 'variant', 'shippingRate', 'order', 'shipment', 'orderRefund', 'tier', 'sponsorship', 'agreement', 'deliverable', 'publicProof', 'paidRequest', 'ticketType', 'eventRefund'] as $parameter) {
            Route::pattern($parameter, '[0-9]{1,18}');
        }

        $this->commands([GrantAdmin::class, SetNationalTerm::class, ExpireInvoices::class, ResolveVoting::class, GenerateDuesCommand::class, EvaluateArrearsCommand::class, ExpireListings::class, PruneMedia::class, EvaluatePartners::class, ComputeResponseMetrics::class, EvaluateRatings::class, PurgeGuestData::class, ReleaseExpiredTickets::class, PruneAccountCodes::class, ReleaseExpiredOrders::class]);

        // `artisan serve` hanya meneruskan sebagian variabel lingkungan. Tanpa TEMP, PHP di
        // Windows tidak bisa membuat berkas sementara sehingga unggahan selalu gagal.
        ServeCommand::$passthroughVariables = array_values(array_unique(
            [...ServeCommand::$passthroughVariables, 'TEMP', 'TMP']
        ));

        // Batas per akun menahan tebakan password; batas per IP menahan coba banyak email.
        RateLimiter::for('login', function (Request $request) {
            $email = $request->input('email');

            return [
                Limit::perMinute(20)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by('akun:'.Str::lower(is_string($email) ? $email : '').'|'.$request->ip()),
            ];
        });
        RateLimiter::for('account', function (Request $request) {
            $email = $request->input('email');

            return [
                Limit::perMinute(20)->by('akun-ip:'.$request->ip()),
                Limit::perMinute(10)->by('akun-email:'.Str::lower(is_string($email) ? $email : '')),
            ];
        });
        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(10)->by('akun:'.$request->user()?->id));
        RateLimiter::for('registrations', fn (Request $request) => Limit::perMinute(10)->by('registrasi:'.$request->user()?->id));
        RateLimiter::for('community', fn (Request $request) => Limit::perMinute(20)->by('komunitas:'.$request->user()?->id));
        // Daftar hadir tanpa akun: batas per IP.
        RateLimiter::for('rsvp', fn (Request $request) => Limit::perMinute(5)->by('rsvp:'.$request->ip()));
        RateLimiter::for('media', fn (Request $request) => Limit::perMinute(30)->by('media:'.$request->user()?->id));
        RateLimiter::for('public', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
    }
}
