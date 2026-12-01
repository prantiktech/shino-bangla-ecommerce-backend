<?php

namespace App\Providers;

use App\Enums\RoleName;
use App\Events\ContactVerified;
use App\Events\OrderPlaced;
use App\Events\OrderStatusChanged;
use App\Listeners\CloseIncompleteOrders;
use App\Listeners\LinkGuestOrders;
use App\Listeners\SendOrderNotifications;
use App\Models\Banner;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Media;
use App\Models\OptionType;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\ProductOptionValue;
use App\Models\ProductVariant;
use App\Models\PurchaseEntry;
use App\Models\Review;
use App\Models\User;
use App\Services\Auth\IdentifierNormalizer;
use App\Services\Fraud\FraudCheckManager;
use App\Services\Media\MediaManager;
use App\Services\Media\MediaStorage;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
        $this->app->singleton(FraudCheckManager::class);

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
        $this->configureRateLimiting();
        $this->configureEventListeners();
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
     * Who listens for what. Kept explicit rather than discovered, so the
     * consequences of an event are visible in one place.
     */
    protected function configureEventListeners(): void
    {
        Event::listen(ContactVerified::class, LinkGuestOrders::class);
        Event::listen(OrderPlaced::class, [SendOrderNotifications::class, 'placed']);
        Event::listen(OrderPlaced::class, [CloseIncompleteOrders::class, 'placed']);
        Event::listen(OrderStatusChanged::class, [SendOrderNotifications::class, 'statusChanged']);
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

        // Short, stable names in polymorphic columns (which image belongs to
        // what, what an activity log entry is about) instead of class names
        // that break on a rename. Deliberately not enforced: User and Role are
        // left out because rows already stored against their class names -
        // tokens, role assignments - would stop resolving.
        Relation::morphMap([
            'banner' => Banner::class,
            'brand' => Brand::class,
            'category' => Category::class,
            'media' => Media::class,
            'option_type' => OptionType::class,
            'product' => Product::class,
            'product_option_value' => ProductOptionValue::class,
            'product_variant' => ProductVariant::class,
            'product_import' => ProductImport::class,
            'purchase_entry' => PurchaseEntry::class,
            'review' => Review::class,
        ]);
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
     * Authentication endpoints are limited far more tightly than the rest of
     * the API, and by credential as well as by IP, so that neither a targeted
     * guess at one account nor a spray from one host is cheap.
     */
    protected function configureRateLimiting(): void
    {
        // Public catalogue pages are exempt from the two general limiters and
        // carry their own, higher one: a server-rendered storefront fetches
        // every page for every visitor from one address, and would otherwise
        // throttle itself at the first busy minute.
        RateLimiter::for('api', static fn (Request $request): Limit => $request->routeIs('api.v1.catalog.*', 'api.v1.couriers.webhook')
            ? Limit::none()
            : Limit::perMinute((int) config('security.rate_limits.api'))
                ->by($request->user()?->getAuthIdentifier() ?? $request->ip()));

        RateLimiter::for('catalog', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.catalog')
        )->by('catalog:'.$request->ip()));

        // Courier webhooks are likewise exempt and limited on their own: a
        // courier sends every parcel's updates from one address, and a busy
        // afternoon of deliveries would trip the general limit.
        RateLimiter::for('courier-webhook', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.courier_webhook')
        )->by('courier-webhook:'.$request->ip()));

        // Applied before authentication, so it is keyed on the caller's address
        // rather than their identity. Its ceiling is generous: it exists to stop
        // unbounded probing with bad tokens, not to police normal traffic.
        // Catalogue pages authenticate nobody, so there is nothing to probe.
        RateLimiter::for('guest', static fn (Request $request): Limit => $request->routeIs('api.v1.catalog.*', 'api.v1.couriers.webhook')
            ? Limit::none()
            : Limit::perMinute((int) config('security.rate_limits.guest'))->by('guest:'.$request->ip()));

        RateLimiter::for('login', function (Request $request): array {
            $perMinute = (int) config('security.rate_limits.login');

            return [
                Limit::perMinute($perMinute)->by('login:'.$this->loginKey($request).'|'.$request->ip()),
                Limit::perMinute($perMinute * 4)->by('login-host:'.$request->ip()),
            ];
        });

        RateLimiter::for('register', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.register')
        )->by('register:'.$request->ip()));

        RateLimiter::for('password-reset', function (Request $request): array {
            $perMinute = (int) config('security.rate_limits.password_reset');

            return [
                Limit::perMinute($perMinute)->by('password-reset:'.$this->loginKey($request)),
                Limit::perMinute($perMinute)->by('password-reset-host:'.$request->ip()),
            ];
        });

        // Requests that make the application send a code. The per-address
        // cooldown lives in OtpService; this caps how many addresses one host
        // can make it message.
        RateLimiter::for('otp-send', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.otp_send')
        )->by('otp-send-host:'.$request->ip()));

        // Guessing codes. Each code also dies after a few wrong guesses; this
        // stops a host cycling through fresh codes as fast as it can request
        // them.
        RateLimiter::for('otp-verify', function (Request $request): array {
            $perMinute = (int) config('security.rate_limits.otp_verify');

            return [
                Limit::perMinute($perMinute)->by('otp-verify:'.$this->loginKey($request).'|'.$request->ip()),
                Limit::perMinute($perMinute * 3)->by('otp-verify-host:'.$request->ip()),
            ];
        });

        RateLimiter::for('google', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.google')
        )->by('google:'.$request->ip()));

        // Ordering without an account (Buy Now, and the cart since 2026-11-30)
        // is capped both per mobile number and per host: a number cannot be
        // used to place order after order, and one host cannot work through
        // numbers. A signed-in customer is counted as themselves - a cart
        // checkout carries no phone number, and grouping them by an empty one
        // would put every customer in one bucket.
        RateLimiter::for('guest-order', function (Request $request): array {
            $perMinute = (int) config('security.rate_limits.guest_order');
            $user = $request->user();

            if ($user !== null) {
                return [Limit::perMinute($perMinute)->by('order-account:'.$user->getAuthIdentifier())];
            }

            $phone = (string) $request->input('phone');

            return [
                Limit::perMinute($perMinute)->by('guest-order:'.$phone),
                Limit::perMinute($perMinute * 2)->by('guest-order-host:'.$request->ip()),
            ];
        });

        // Tracking answers the same way for a wrong pair as for an unknown
        // order, so the only way to learn anything from it is to try many -
        // which this stops.
        RateLimiter::for('order-track', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.order_track')
        )->by('order-track:'.$request->ip()));

        // Opening a payment session costs a call to the gateway, and a guest
        // needs only an order number and a phone number to ask for one.
        RateLimiter::for('payment-start', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.payment_start')
        )->by('payment-start:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // The contact form and the newsletter box are the two things anybody
        // at all can write to, so they are kept deliberately slow.
        // The business application form carries five files of up to 4 MB, so
        // it is limited per hour rather than per minute.
        RateLimiter::for('business-application', static fn (Request $request): Limit => Limit::perHour(
            (int) config('security.rate_limits.business_application')
        )->by('business-application:'.$request->ip()));

        // Reported on every cart change and as the checkout form is filled
        // in, so it is generous - it only has to stop one host flooding the
        // list staff ring from.
        RateLimiter::for('incomplete-order', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.incomplete_order')
        )->by('incomplete-order:'.$request->ip()));

        RateLimiter::for('contact', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.contact')
        )->by('contact:'.$request->ip()));

        // Review photos are uploaded by ordinary customers, and each one costs
        // an image resize.
        // Any customer may review any product, so writing reviews is limited
        // per account per hour: enough for an honest afternoon of catching
        // up, not enough to flood the moderation queue.
        RateLimiter::for('review', static fn (Request $request): Limit => Limit::perHour(
            (int) config('security.rate_limits.review')
        )->by('review:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        RateLimiter::for('review-photo', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.review_photo')
        )->by('review-photo:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // View tracking is called on every page a shopper opens, so its
        // ceiling is generous - it exists to stop one machine inventing
        // traffic, not to police browsing.
        RateLimiter::for('track', static fn (Request $request): Limit => Limit::perMinute(
            (int) config('security.rate_limits.track')
        )->by('track:'.$request->ip()));
    }

    /**
     * The `login` field in its canonical form, so that 01712345678 and
     * +8801712345678 share one rate limit bucket instead of doubling the
     * allowance.
     */
    protected function loginKey(Request $request): string
    {
        $raw = (string) $request->input('login');

        return $this->app->make(IdentifierNormalizer::class)->normalize($raw)->value ?? Str::lower(trim($raw));
    }
}
