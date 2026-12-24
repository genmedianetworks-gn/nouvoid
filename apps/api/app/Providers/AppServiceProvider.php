<?php

namespace App\Providers;

use App\Console\Commands\Setup\AddRegional;
use App\Console\Commands\Setup\ListOrganizations;
use App\Console\Commands\Setup\LoadFounders;
use App\Console\Commands\Setup\SetAccount;
use App\Console\Commands\Setup\SetRule;
use App\Console\Commands\Setup\SetTariff;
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
use App\Modules\Identity\Console\DeleteDueAccounts;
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
use App\Support\Memo;
use App\Support\ProductionGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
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
        $this->app->scoped(Memo::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Ingatan izin berlaku sampai ada yang menulis ke database.
        DB::listen(function (QueryExecuted $query) {
            // Query lambat dicatat tanpa nilai yang diikat.
            if ($query->time > config('database.slow_query_ms')) {
                Log::warning('query lambat', ['ms' => (int) $query->time, 'sql' => $query->sql]);
            }
            if (preg_match('/^\s*(select|explain)\b/i', $query->sql) !== 1) {
                $this->app->make(Memo::class)->flush();
            }
        });
        Event::listen(TransactionRolledBack::class, fn () => $this->app->make(Memo::class)->flush());

        ProductionGuard::check($this->app->environment(), (bool) config('app.debug'), config('mail.default'));
        if (config('app.trusted_proxies') !== []) {
            TrustProxies::at(config('app.trusted_proxies'));
        }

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
        foreach (['organization', 'unit', 'position', 'term', 'assignment', 'invoice', 'payment', 'account', 'expense', 'reversal', 'entry', 'approval', 'due', 'memberRegistration', 'chapterRegistration', 'forumCategory', 'thread', 'post', 'listing', 'violation', 'restriction', 'partner', 'partnerReview', 'placement', 'voucher', 'inquiry', 'claim', 'downgrade', 'event', 'committee', 'budgetLine', 'registration', 'receipt', 'income', 'orgReport', 'product', 'variant', 'shippingRate', 'order', 'shipment', 'orderRefund', 'tier', 'sponsorship', 'agreement', 'deliverable', 'publicProof', 'paidRequest', 'ticketType', 'eventRefund', 'decision', 'appeal', 'document', 'election', 'candidate', 'prize', 'draw'] as $parameter) {
            Route::pattern($parameter, '[0-9]{1,18}');
        }

        $this->commands([GrantAdmin::class, SetNationalTerm::class, ExpireInvoices::class, ResolveVoting::class, GenerateDuesCommand::class, EvaluateArrearsCommand::class, ExpireListings::class, PruneMedia::class, EvaluatePartners::class, ComputeResponseMetrics::class, EvaluateRatings::class, PurgeGuestData::class, ReleaseExpiredTickets::class, PruneAccountCodes::class, AddRegional::class, LoadFounders::class, DeleteDueAccounts::class, ListOrganizations::class, SetAccount::class, SetRule::class, SetTariff::class, ReleaseExpiredOrders::class]);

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
        // Batas umum: baca lebih longgar daripada ubah. Rute sensitif punya batas tambahan yang lebih ketat.
        RateLimiter::for('api', function (Request $request) {
            $who = $request->user()?->id ?? $request->ip();

            return $request->isMethodSafe()
                ? Limit::perMinute(240)->by('baca:'.$who)
                : Limit::perMinute(120)->by('ubah:'.$who);
        });
        // Keputusan uang dan penautan akun; check-in lebih longgar karena dipindai beruntun di pintu.
        RateLimiter::for('money', fn (Request $request) => Limit::perMinute(30)->by('uang:'.$request->user()?->id));
        RateLimiter::for('checkin', fn (Request $request) => Limit::perMinute(90)->by('checkin:'.$request->user()?->id));
        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(10)->by('akun:'.$request->user()?->id));
        RateLimiter::for('registrations', fn (Request $request) => Limit::perMinute(10)->by('registrasi:'.$request->user()?->id));
        RateLimiter::for('community', fn (Request $request) => Limit::perMinute(20)->by('komunitas:'.$request->user()?->id));
        // Daftar hadir tanpa akun: batas per IP.
        // Selain per IP, pendaftaran tamu dibatasi per nomor HP dan per event.
        RateLimiter::for('rsvp', function (Request $request) {
            $limits = [Limit::perMinute(5)->by('rsvp:'.$request->ip())];
            if ($request->isMethod('post')) {
                $phone = $request->input('phone');
                $digits = preg_replace('/\D+/', '', is_string($phone) ? $phone : '');
                $event = $request->route('event');
                $limits[] = Limit::perHour(10)->by('rsvp-hp:'.preg_replace('/^(62|0)/', '', $digits));
                $limits[] = Limit::perMinute(60)->by('rsvp-event:'.(is_object($event) ? $event->getKey() : $event));
            }

            return $limits;
        });
        RateLimiter::for('password', fn (Request $request) => Limit::perMinute(5)->by('sandi:'.$request->user()?->id));
        RateLimiter::for('media', fn (Request $request) => Limit::perMinute(30)->by('media:'.$request->user()?->id));
        RateLimiter::for('public', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
    }
}
