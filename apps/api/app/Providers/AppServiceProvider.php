<?php

namespace App\Providers;

use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Membership\Models\Motorcycle;
use App\Modules\Membership\Policies\MemberProfilePolicy;
use App\Modules\Membership\Policies\MotorcyclePolicy;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Policies\OrganizationPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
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

        // Batas per akun menahan tebakan password; batas per IP menahan coba banyak email.
        RateLimiter::for('login', function (Request $request) {
            $email = $request->input('email');

            return [
                Limit::perMinute(20)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by('akun:'.Str::lower(is_string($email) ? $email : '').'|'.$request->ip()),
            ];
        });
        RateLimiter::for('public', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
    }
}
