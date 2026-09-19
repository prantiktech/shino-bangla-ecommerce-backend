<?php

namespace App\Providers;

use App\Enums\RoleName;
use App\Models\User;
use App\Services\Media\MediaManager;
use App\Services\Media\MediaStorage;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(MediaManager::class);

        // The driver chosen in config/media.php; swapping to an external media
        // service changes this binding and nothing that depends on it.
        $this->app->bind(MediaStorage::class, static fn ($app): MediaStorage => $app->make(MediaManager::class)->driver());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureUrls();
        $this->configureProxies();
        $this->configureModels();
        $this->configureCommands();
        $this->configurePasswordPolicy();
        $this->configureAuthorization();
        $this->configureNotificationLinks();
        $this->configureRateLimiting();
    }

    /**
     * Generated URLs must match the scheme clients actually use, otherwise
     * signed URLs - password reset and email verification links - fail their
     * signature check the moment TLS is terminated by a proxy.
     */
    protected function configureUrls(): void
    {
        if (config('app.force_https')) {
            URL::forceScheme('https');
        }
    }

    /**
     * Behind a load balancer the client IP arrives in X-Forwarded-For. Without
     * trusting the proxy, every request appears to come from the balancer and
     * the per-IP rate limits collapse into a single shared bucket.
     */
    protected function configureProxies(): void
    {
        $proxies = config('security.trusted_proxies');

        if ($proxies !== null && $proxies !== []) {
            TrustProxies::at($proxies);
        }
    }

    /**
     * Fail loudly in development on the mistakes that are silent in production:
     * N+1 queries, assignments to attributes that do not exist, and access to
     * attributes that were never loaded.
     */
    protected function configureModels(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());
        Model::automaticallyEagerLoadRelationships();
    }

    protected function configureCommands(): void
    {
        DB::prohibitDestructiveCommands($this->app->isProduction());
    }

    /**
     * One password policy, applied everywhere a password is chosen, by way of
     * `Password::defaults()` in the form requests.
     */
    protected function configurePasswordPolicy(): void
    {
        Password::defaults(function (): Password {
            $rule = Password::min((int) config('security.password.min_length'))
                ->letters()
                ->mixedCase()
                ->numbers()
                ->symbols();

            return config('security.password.uncompromised')
                ? $rule->uncompromised()
                : $rule;
        });
    }

    /**
     * The super administrator bypasses every gate. Returning null - rather than
     * false - for everyone else is essential: false would short circuit the
     * check and deny access that a policy would otherwise have granted.
     */
    protected function configureAuthorization(): void
    {
        Gate::before(static function (User $user): ?bool {
            return $user->hasRole(RoleName::SuperAdmin->value) ? true : null;
        });

        // Guards the OpenAPI UI. Scramble already opens it in local; outside
        // local it stays shut unless a shared secret is configured and matches.
        Gate::define('viewApiDocs', static function (?User $user, ?Request $request = null): bool {
            $expected = (string) config('security.docs_token');
            $presented = (string) ($request ?? request())->header('X-Docs-Token', '');

            return $expected !== '' && hash_equals($expected, $presented);
        });
    }

    /**
     * Password reset and email verification mails must land in the SPA, not on
     * an API endpoint. The verification link carries the complete signed API
     * URL so the frontend can call it verbatim; rebuilding it there would break
     * the signature.
     */
    protected function configureNotificationLinks(): void
    {
        ResetPassword::createUrlUsing(static function (User $user, string $token): string {
            $query = http_build_query([
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ]);

            return config('app.frontend_url').'/reset-password?'.$query;
        });

        VerifyEmail::createUrlUsing(static function (User $user): string {
            $signedUrl = URL::temporarySignedRoute(
                'api.v1.auth.email.verify',
                now()->addMinutes((int) config('auth.verification.expire', 60)),
                [
                    'id' => $user->getKey(),
                    'hash' => sha1($user->getEmailForVerification()),
                ],
            );

            return config('app.frontend_url').'/verify-email?'.http_build_query([
                'verify_url' => $signedUrl,
            ]);
        });
    }

    /**
     * Authentication endpoints are limited far more tightly than the rest of
     * the API, and by credential as well as by IP, so that neither a targeted
     * guess at one account nor a spray from one host is cheap.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.api')
        )->by($request->user()?->getAuthIdentifier() ?? $request->ip()));

        // Applied before authentication, so it is keyed on the caller's address
        // rather than their identity. Its ceiling is generous: it exists to stop
        // unbounded probing with bad tokens, not to police normal traffic.
        RateLimiter::for('guest', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.guest')
        )->by('guest:'.$request->ip()));

        RateLimiter::for('login', static function (Request $request): array {
            $perMinute = (int) config('security.rate_limits.login');
            $email = Str::lower((string) $request->input('email'));

            return [
                Limit::perMinute($perMinute)->by('login:'.$email.'|'.$request->ip()),
                Limit::perMinute($perMinute * 4)->by('login-host:'.$request->ip()),
            ];
        });

        RateLimiter::for('register', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.register')
        )->by('register:'.$request->ip()));

        RateLimiter::for('password-reset', static function (Request $request): array {
            $perMinute = (int) config('security.rate_limits.password_reset');
            $email = Str::lower((string) $request->input('email'));

            return [
                Limit::perMinute($perMinute)->by('password-reset:'.$email),
                Limit::perMinute($perMinute)->by('password-reset-host:'.$request->ip()),
            ];
        });

        RateLimiter::for('email-verification', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.email_verification')
        )->by('email-verification:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
    }
}
