<?php

namespace App\Providers;

use App\Models\Did;
use App\Services\FreeSwitch\EslClient;
use App\Models\SipAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Observers\UserObserver;
use App\Policies\DidPolicy;
use App\Policies\SipAccountPolicy;
use App\Policies\TransactionPolicy;
use App\Policies\UserPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     */
    protected array $policies = [
        User::class => UserPolicy::class,
        SipAccount::class => SipAccountPolicy::class,
        Did::class => DidPolicy::class,
        Transaction::class => TransactionPolicy::class,
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(EslClient::class, fn () => new EslClient(
            (string) config('freeswitch.esl_host'),
            (int) config('freeswitch.esl_port'),
            (string) config('freeswitch.esl_password'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Application timezone (admin-configurable via the `timezone` system
        // setting, default Asia/Dhaka = GMT+6). The Python engine stores CDR
        // timestamps in SERVER-LOCAL time (MySQL NOW()), and the server runs in
        // GMT+6 — so the app timezone MUST match, otherwise Eloquent misreads the
        // stored values (UTC default would shift every timestamp by 6 hours and
        // the CallRecord display accessor would double-shift to +12). Setting it
        // here overrides config at runtime so it works even with a cached config.
        try {
            $tz = \App\Models\SystemSetting::get('timezone', config('app.timezone'));
            if ($tz) {
                config(['app.timezone' => $tz, 'app.display_timezone' => $tz]);
                date_default_timezone_set($tz);
            }
        } catch (\Throwable $e) {
            // settings table not migrated yet (e.g. during install) — keep config default
        }

        // Force HTTPS when behind Cloudflare proxy (Flexible SSL)
        if (request()->header('X-Forwarded-Proto') === 'https' || config('app.env') === 'production') {
            URL::forceScheme('https');
        }

        // Register MD5-compatible auth provider (for migrated WebLink passwords)
        Auth::provider('md5_compatible', function ($app, array $config) {
            return new \App\Auth\Md5CompatibleUserProvider(
                $app['hash'],
                $config['model']
            );
        });

        // Register policies
        foreach ($this->policies as $model => $policy) {
            Gate::policy($model, $policy);
        }

        // KYC portal provisioning API: one server, keyed by its IP
        RateLimiter::for('kyc-api', fn (Request $request) => Limit::perMinute(60)->by('kyc-api:' . $request->ip()));
        // Login: 10 tries a minute per IP; and per username, but only counting whitelisted IPs, so an
        // outsider guessing a username cannot lock the real KYC server out of its own account.
        RateLimiter::for('kyc-api-login', function (Request $request) {
            $limits = [Limit::perMinute(10)->by('kyc-api-login:ip:' . $request->ip())];
            if (\App\Models\KycApiClient::anyActiveAllows((string) $request->ip())) {
                $username = $request->input('username');
                $limits[] = Limit::perMinute(10)->by('kyc-api-login:user:' . strtolower(mb_substr(is_string($username) ? $username : '', 0, 50)));
            }

            return $limits;
        });

        // API rate limiting
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Sync PJSIP realtime when a user is suspended/disabled/re-enabled
        User::observe(UserObserver::class);
    }
}
