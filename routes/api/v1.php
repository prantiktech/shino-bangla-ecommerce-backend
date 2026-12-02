<?php

use App\Enums\CourierName;
use App\Enums\FraudProviderName;
use App\Http\Controllers\Api\V1\Admin\AccountingController;
use App\Http\Controllers\Api\V1\Admin\ActivityLogController;
use App\Http\Controllers\Api\V1\Admin\BannerController;
use App\Http\Controllers\Api\V1\Admin\BrandController;
use App\Http\Controllers\Api\V1\Admin\BusinessApplicationController as AdminBusinessApplicationController;
use App\Http\Controllers\Api\V1\Admin\CategoryController;
use App\Http\Controllers\Api\V1\Admin\ContactMessageController as AdminContactMessageController;
use App\Http\Controllers\Api\V1\Admin\ContactRuleController;
use App\Http\Controllers\Api\V1\Admin\CouponController;
use App\Http\Controllers\Api\V1\Admin\CourierController;
use App\Http\Controllers\Api\V1\Admin\CustomerController;
use App\Http\Controllers\Api\V1\Admin\DashboardController;
use App\Http\Controllers\Api\V1\Admin\ExpenseCategoryController;
use App\Http\Controllers\Api\V1\Admin\ExpenseController;
use App\Http\Controllers\Api\V1\Admin\FaqController as AdminFaqController;
use App\Http\Controllers\Api\V1\Admin\FlashSaleController;
use App\Http\Controllers\Api\V1\Admin\FraudCheckController;
use App\Http\Controllers\Api\V1\Admin\FraudProviderController;
use App\Http\Controllers\Api\V1\Admin\HomeSectionController;
use App\Http\Controllers\Api\V1\Admin\IncompleteOrderController as AdminIncompleteOrderController;
use App\Http\Controllers\Api\V1\Admin\InventoryController;
use App\Http\Controllers\Api\V1\Admin\MediaController;
use App\Http\Controllers\Api\V1\Admin\NewsletterController as AdminNewsletterController;
use App\Http\Controllers\Api\V1\Admin\OptionTypeController;
use App\Http\Controllers\Api\V1\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\V1\Admin\PageController as AdminPageController;
use App\Http\Controllers\Api\V1\Admin\ProductBulkController;
use App\Http\Controllers\Api\V1\Admin\ProductController;
use App\Http\Controllers\Api\V1\Admin\ProductImageController;
use App\Http\Controllers\Api\V1\Admin\ProductTransferController;
use App\Http\Controllers\Api\V1\Admin\PurchaseController;
use App\Http\Controllers\Api\V1\Admin\RefundController;
use App\Http\Controllers\Api\V1\Admin\ReportController;
use App\Http\Controllers\Api\V1\Admin\ReviewController as AdminReviewController;
use App\Http\Controllers\Api\V1\Admin\SettingAssetController;
use App\Http\Controllers\Api\V1\Admin\SettingController;
use App\Http\Controllers\Api\V1\Admin\ShipmentController;
use App\Http\Controllers\Api\V1\Admin\ShipmentScanController;
use App\Http\Controllers\Api\V1\Admin\ShippingZoneController;
use App\Http\Controllers\Api\V1\Admin\StaffOrderController;
use App\Http\Controllers\Api\V1\Auth\AccessTokenController;
use App\Http\Controllers\Api\V1\Auth\GoogleLoginController;
use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\LogoutController;
use App\Http\Controllers\Api\V1\Auth\OtpController;
use App\Http\Controllers\Api\V1\Auth\PasswordController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Catalog\BrandController as CatalogBrandController;
use App\Http\Controllers\Api\V1\Catalog\CategoryController as CatalogCategoryController;
use App\Http\Controllers\Api\V1\Catalog\ProductController as CatalogProductController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\Couriers\CourierWebhookController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\Payments\SslCommerzController;
use App\Http\Controllers\Api\V1\PermissionController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PublicSettingsController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\Shop\AddressController;
use App\Http\Controllers\Api\V1\Shop\BuyNowController;
use App\Http\Controllers\Api\V1\Shop\CartController;
use App\Http\Controllers\Api\V1\Shop\CheckoutController;
use App\Http\Controllers\Api\V1\Shop\IncompleteOrderController as ShopIncompleteOrderController;
use App\Http\Controllers\Api\V1\Shop\OrderController;
use App\Http\Controllers\Api\V1\Shop\OrderPaymentController;
use App\Http\Controllers\Api\V1\Shop\OrderPhoneCodeController;
use App\Http\Controllers\Api\V1\Shop\RecentlyViewedController;
use App\Http\Controllers\Api\V1\Shop\ShippingController;
use App\Http\Controllers\Api\V1\Shop\WishlistController;
use App\Http\Controllers\Api\V1\StaffController;
use App\Http\Controllers\Api\V1\Storefront\BusinessApplicationController;
use App\Http\Controllers\Api\V1\Storefront\ContactMessageController;
use App\Http\Controllers\Api\V1\Storefront\ContentController;
use App\Http\Controllers\Api\V1\Storefront\HomeController;
use App\Http\Controllers\Api\V1\Storefront\NewsletterController;
use App\Http\Controllers\Api\V1\Storefront\ReviewController;
use App\Http\Controllers\Api\V1\Storefront\ReviewPhotoController;
use App\Http\Controllers\Api\V1\Storefront\SitemapController;
use App\Http\Controllers\Api\V1\Storefront\TrackViewController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Version 1
|--------------------------------------------------------------------------
|
| Authenticated routes carry two middleware, always together:
|
|   auth:sanctum  the bearer token is valid and unexpired
|   active        the account behind it has not since been deactivated
|
| Back office routes add `permission:<name>`, never `role:<name>`. Checking
| permissions keeps roles free to be re-cut without touching route files.
|
*/

/*
 * Public liveness check. Unauthenticated on purpose: a monitor that needs a
 * credential stops working the moment that credential expires, which is
 * exactly when it is most needed.
 *
 * `/up` is Laravel's own check and answers with HTML; this one answers with
 * JSON, for callers that speak only to this API.
 */
Route::get('health', HealthController::class)->name('health');

/*
 * Store name, contact details, logo and the payment methods on offer. The same
 * for every visitor, so browsers and a CDN may cache it.
 */
Route::get('settings', PublicSettingsController::class)
    ->middleware('cache.public:300,600')
    ->name('settings.public');

/*
 * The shop window: categories, brands and products as shoppers see them.
 *
 * Public, and cacheable by browsers and a CDN for anonymous visitors. These
 * routes are exempt from the general `api` and `guest` limiters and carry the
 * higher `catalog` one instead - see AppServiceProvider::configureRateLimiting.
 */
Route::name('catalog.')->middleware(['throttle:catalog', 'cache.public:60,300'])->group(function (): void {
    Route::get('categories', [CatalogCategoryController::class, 'index'])->name('categories.index');
    Route::get('categories/{slug}', [CatalogCategoryController::class, 'show'])->name('categories.show');

    Route::get('brands', [CatalogBrandController::class, 'index'])->name('brands.index');
    Route::get('brands/{slug}', [CatalogBrandController::class, 'show'])->name('brands.show');

    Route::get('products', [CatalogProductController::class, 'index'])->name('products.index');
    Route::get('products/facets', [CatalogProductController::class, 'facets'])->name('products.facets');
    Route::get('products/suggest', [CatalogProductController::class, 'suggest'])->name('products.suggest');
    Route::get('products/{slug}', [CatalogProductController::class, 'show'])->name('products.show');
    Route::get('products/{slug}/related', [CatalogProductController::class, 'related'])->name('products.related');

    Route::get('locations', [ShippingController::class, 'locations'])->name('locations.index');
    Route::get('shipping/zones', [ShippingController::class, 'zones'])->name('shipping.zones');

    /*
     * The front page, as the owner arranged it: every section in one call.
     * Cached whole, with prices and stock laid over it fresh.
     */
    Route::get('home', HomeController::class)->name('home');

    Route::get('pages', [ContentController::class, 'pages'])->name('pages.index');
    Route::get('pages/{slug}', [ContentController::class, 'page'])->name('pages.show');
    Route::get('faqs', [ContentController::class, 'faqs'])->name('faqs.index');

    Route::get('products/{slug}/reviews', [ReviewController::class, 'index'])->name('products.reviews');

    /*
     * The slugs the frontend needs to write its sitemap.xml. One `type` at a
     * time - ten thousand products do not belong in one response.
     */
    Route::get('sitemap', SitemapController::class)->name('sitemap');
});

/*
 * The contact form and the mailing list. Both are open to anybody, so both
 * carry a honeypot and their own rate limit.
 */
Route::post('contact', [ContactMessageController::class, 'store'])
    ->middleware(['optional.auth', 'throttle:contact'])
    ->name('contact.store');

/*
 * Business applications: the wholesale enquiry form, with the trade licence
 * and national ID attached. Open to anybody, signed in or not; the documents
 * go to private storage, never to a public link.
 */
Route::post('business-applications', [BusinessApplicationController::class, 'store'])
    ->middleware(['optional.auth', 'throttle:business-application'])
    ->name('business-applications.store');

Route::post('newsletter/subscribe', [NewsletterController::class, 'subscribe'])
    ->middleware('throttle:contact')
    ->name('newsletter.subscribe');

Route::post('newsletter/unsubscribe', [NewsletterController::class, 'unsubscribe'])
    ->name('newsletter.unsubscribe');

/*
 * "Somebody is looking at this." Counted after the response is sent, and
 * stored as a one-day hash - the shop counts visitors without recording them.
 */
Route::post('track/view', TrackViewController::class)
    ->middleware('throttle:track')
    ->name('track.view');

/*
 * The cart. Visitors and signed-in customers use the same endpoints: a
 * visitor's cart is held by the token issued with their first item and sent
 * back as `X-Cart-Token`, and is folded into their account by `cart/claim`
 * when they sign in.
 */
Route::prefix('cart')->name('cart.')->middleware('optional.auth')->group(function (): void {
    Route::get('/', [CartController::class, 'show'])->name('show');
    Route::post('items', [CartController::class, 'store'])->name('items.store');
    Route::patch('items/{item}', [CartController::class, 'update'])->whereNumber('item')->name('items.update');
    Route::delete('items/{item}', [CartController::class, 'destroy'])->whereNumber('item')->name('items.destroy');

    Route::post('items/{item}/save-for-later', [CartController::class, 'saveForLater'])
        ->whereNumber('item')
        ->name('items.save');

    Route::post('items/{item}/move-to-cart', [CartController::class, 'moveToCart'])
        ->whereNumber('item')
        ->name('items.unsave');

    Route::put('coupon', [CartController::class, 'applyCoupon'])->name('coupon.apply');
    Route::delete('coupon', [CartController::class, 'removeCoupon'])->name('coupon.remove');
});

Route::post('cart/claim', [CartController::class, 'claim'])
    ->middleware(['auth:sanctum', 'active'])
    ->name('cart.claim');

/*
 * Buy Now: one item, ordered from its product page without an account.
 *
 * A visitor must give a mobile number - it confirms the order, tracks it, and
 * is what joins the order to an account later. Placing one is limited per
 * number and per address, since it is the only way to order without signing in.
 */
Route::prefix('buy-now')->name('buy-now.')->middleware('optional.auth')->group(function (): void {
    Route::post('quote', [BuyNowController::class, 'quote'])->name('quote');

    Route::post('/', [BuyNowController::class, 'store'])
        ->middleware('throttle:guest-order')
        ->name('store');
});

/*
 * Checkout: the cart as an order, signed in or not (owner's decision,
 * 2026-11-30 - until then only Buy Now took guest orders). A visitor's cart is
 * the one in `X-Cart-Token`, and they give a name, mobile number and address
 * as for Buy Now. `Idempotency-Key` on the order makes a retried request
 * return the order already placed instead of placing a second one.
 */
Route::middleware('optional.auth')->group(function (): void {
    Route::post('checkout/quote', [CheckoutController::class, 'quote'])->name('checkout.quote');

    Route::post('checkout', [CheckoutController::class, 'store'])
        ->middleware('throttle:guest-order')
        ->name('checkout.store');
});

/*
 * A cart or Buy Now form the customer has not ordered yet, so the shop can
 * ring them if they never do. Signed in or not; who they are comes from the
 * token.
 */
Route::post('incomplete-orders', [ShopIncompleteOrderController::class, 'store'])
    ->middleware(['optional.auth', 'throttle:incomplete-order'])
    ->name('incomplete-orders.store');

/*
 * The code that proves an order's mobile number, when the shop's Order
 * settings ask for one. Same limits as every other code.
 */
Route::post('orders/phone-code', [OrderPhoneCodeController::class, 'store'])
    ->middleware('throttle:otp-send')
    ->name('orders.phone-code');

/*
 * Tracking an order without signing in: its number and the mobile number it
 * was placed with. A wrong pair answers exactly as an unknown order does.
 */
Route::get('orders/track', [OrderController::class, 'track'])
    ->middleware('throttle:order-track')
    ->name('orders.track');

/*
 * Paying for an order that has already been placed - a first attempt whose
 * gateway session could not be opened, or a retry after one was refused. A
 * guest proves the order is theirs with the number it was placed with.
 */
Route::post('orders/{number}/pay', [OrderPaymentController::class, 'store'])
    ->middleware(['optional.auth', 'throttle:payment-start'])
    ->name('orders.pay');

/*
 * SSLCommerz.
 *
 * The three redirect routes are landed on by the shopper's browser being
 * posted back from the gateway, and answer with a redirect into the frontend -
 * the only endpoints in this API that are not JSON. `ipn` is the gateway's own
 * server calling this one, and is what settles an order when the shopper
 * closes the tab before coming back.
 *
 * Nothing in these requests is trusted: only the transaction id and validation
 * id are read from them, and the gateway is then asked directly what happened.
 */
Route::prefix('payments/sslcommerz')->name('payments.sslcommerz.')->group(function (): void {
    Route::post('success', [SslCommerzController::class, 'success'])->name('success');
    Route::post('fail', [SslCommerzController::class, 'fail'])->name('fail');
    Route::post('cancel', [SslCommerzController::class, 'cancel'])->name('cancel');
    Route::post('ipn', [SslCommerzController::class, 'ipn'])->name('ipn');
});

/*
 * Courier webhooks. Each courier's address carries a secret made for it,
 * shown on the courier settings screen for the owner to paste into the
 * courier's merchant panel. Nothing in the body is trusted: only the parcel's
 * reference is read, and the courier's API is asked where it really is.
 */
Route::post('couriers/{courier}/webhook/{secret}', CourierWebhookController::class)
    ->middleware('throttle:courier-webhook')
    ->whereIn('courier', array_column(CourierName::cases(), 'value'))
    ->name('couriers.webhook');

Route::prefix('auth')->name('auth.')->group(function (): void {

    /*
     * Public. Each carries its own tight rate limit on top of the global one.
     *
     * `login` is an email address or a Bangladeshi mobile number throughout.
     * Registering sends a six digit code; the account is usable once
     * `otp/verify` confirms it, which is also what returns the first token.
     */
    Route::post('register', RegisterController::class)
        ->middleware('throttle:register')
        ->name('register');

    Route::post('otp/verify', [OtpController::class, 'verify'])
        ->middleware('throttle:otp-verify')
        ->name('otp.verify');

    Route::post('otp/resend', [OtpController::class, 'resend'])
        ->middleware('throttle:otp-send')
        ->name('otp.resend');

    Route::post('login', LoginController::class)
        ->middleware('throttle:login')
        ->name('login');

    Route::post('google', GoogleLoginController::class)
        ->middleware('throttle:google')
        ->name('google');

    Route::post('forgot-password', [PasswordResetController::class, 'sendCode'])
        ->middleware('throttle:password-reset')
        ->name('password.forgot');

    Route::post('reset-password', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:otp-verify')
        ->name('password.reset');

    /*
     * Authenticated.
     */
    Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
        Route::post('logout', [LogoutController::class, 'destroy'])
            ->name('logout');

        Route::post('logout-all', [LogoutController::class, 'destroyAll'])
            ->name('logout.all');

        Route::put('password', [PasswordController::class, 'update'])
            ->name('password.update');

        Route::get('tokens', [AccessTokenController::class, 'index'])
            ->name('tokens.index');

        Route::delete('tokens/{token}', [AccessTokenController::class, 'destroy'])
            ->whereNumber('token')
            ->name('tokens.destroy');
    });
});

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {

    Route::get('me', [ProfileController::class, 'show'])->name('me.show');
    Route::put('me', [ProfileController::class, 'update'])->name('me.update');

    // Changing email address or mobile number: a code goes to the new one,
    // and the account switches over only once it is entered.
    Route::post('me/contact', [ContactController::class, 'store'])
        ->middleware('throttle:otp-send')
        ->name('me.contact.store');

    Route::post('me/contact/verify', [ContactController::class, 'verify'])
        ->middleware('throttle:otp-verify')
        ->name('me.contact.verify');

    /*
     * The customer's own things.
     */
    Route::get('me/addresses', [AddressController::class, 'index'])->name('me.addresses.index');
    Route::post('me/addresses', [AddressController::class, 'store'])->name('me.addresses.store');
    Route::put('me/addresses/{address}', [AddressController::class, 'update'])->whereNumber('address')->name('me.addresses.update');
    Route::delete('me/addresses/{address}', [AddressController::class, 'destroy'])->whereNumber('address')->name('me.addresses.destroy');

    Route::get('me/orders', [OrderController::class, 'index'])->name('me.orders.index');
    Route::get('me/orders/{number}', [OrderController::class, 'show'])->name('me.orders.show');
    Route::post('me/orders/{number}/cancel', [OrderController::class, 'cancel'])->name('me.orders.cancel');
    Route::get('me/orders/{number}/invoice', [OrderController::class, 'invoice'])->name('me.orders.invoice');

    /*
     * Reviews. Only a delivered order earns one, and nothing appears on the
     * shop until it has been approved.
     */
    Route::get('me/reviewable-items', [ReviewController::class, 'reviewable'])->name('me.reviews.pending');
    Route::get('me/reviews', [ReviewController::class, 'mine'])->name('me.reviews.index');
    Route::post('me/reviews', [ReviewController::class, 'store'])->middleware('throttle:review')->name('me.reviews.store');
    Route::put('me/reviews/{review}', [ReviewController::class, 'update'])->whereNumber('review')->name('me.reviews.update');
    Route::delete('me/reviews/{review}', [ReviewController::class, 'destroy'])->whereNumber('review')->name('me.reviews.destroy');

    Route::post('me/reviews/photos', [ReviewPhotoController::class, 'store'])
        ->middleware('throttle:review-photo')
        ->name('me.reviews.photos.store');

    Route::get('me/wishlist', [WishlistController::class, 'index'])->name('me.wishlist.index');
    Route::post('me/wishlist', [WishlistController::class, 'store'])->name('me.wishlist.store');
    Route::delete('me/wishlist/{product}', [WishlistController::class, 'destroy'])->whereNumber('product')->name('me.wishlist.destroy');

    Route::get('me/recently-viewed', [RecentlyViewedController::class, 'index'])->name('me.recently-viewed.index');
    Route::post('me/recently-viewed', [RecentlyViewedController::class, 'store'])->name('me.recently-viewed.store');

    /*
     * Back office. The store's catalogue, orders and customers routes belong
     * here, each behind its own `permission:` middleware.
     */

    /*
     * Roles are created by the store owner rather than shipped in code, so the
     * role editor needs the whole set of verbs. The permission catalogue is
     * read only: it is fixed in code, and is what the editor draws its
     * checkboxes from.
     */
    Route::get('permissions', [PermissionController::class, 'index'])
        ->middleware('permission:roles.view')
        ->name('permissions.index');

    Route::get('roles', [RoleController::class, 'index'])
        ->middleware('permission:roles.view')
        ->name('roles.index');

    Route::get('roles/{role}', [RoleController::class, 'show'])
        ->middleware('permission:roles.view')
        ->whereNumber('role')
        ->name('roles.show');

    Route::post('roles', [RoleController::class, 'store'])
        ->middleware('permission:roles.create')
        ->name('roles.store');

    Route::put('roles/{role}', [RoleController::class, 'update'])
        ->middleware('permission:roles.update')
        ->whereNumber('role')
        ->name('roles.update');

    Route::delete('roles/{role}', [RoleController::class, 'destroy'])
        ->middleware('permission:roles.delete')
        ->whereNumber('role')
        ->name('roles.destroy');

    /*
     * Staff accounts. Changing which role someone holds additionally requires
     * `roles.assign`, checked in the controller: managing a colleague's details
     * and deciding what they may do are separate responsibilities.
     */
    Route::get('staff', [StaffController::class, 'index'])
        ->middleware('permission:staff.view')
        ->name('staff.index');

    Route::get('staff/{staff}', [StaffController::class, 'show'])
        ->middleware('permission:staff.view')
        ->whereNumber('staff')
        ->name('staff.show');

    Route::post('staff', [StaffController::class, 'store'])
        ->middleware('permission:staff.create')
        ->name('staff.store');

    Route::put('staff/{staff}', [StaffController::class, 'update'])
        ->middleware('permission:staff.update')
        ->whereNumber('staff')
        ->name('staff.update');

    Route::delete('staff/{staff}', [StaffController::class, 'destroy'])
        ->middleware('permission:staff.delete')
        ->whereNumber('staff')
        ->name('staff.destroy');

    /*
     * What one member of staff has done. It is the activity log, so it takes
     * the log's permission, not the staff screen's.
     */
    Route::get('staff/{staff}/activity-log', [ActivityLogController::class, 'forStaff'])
        ->middleware('permission:activity-log.view')
        ->whereNumber('staff')
        ->name('staff.activity-log');
});

/*
|--------------------------------------------------------------------------
| Back office
|--------------------------------------------------------------------------
|
| Everything staff use to run the store sits under /admin, so it can never
| collide with the public storefront URL for the same thing: /products is the
| shop window, /admin/products is the stock room. Each route carries its own
| `permission:` middleware.
|
| The role and staff endpoints above predate this prefix and stay where they
| are, since v1 cannot move them.
|
*/

Route::prefix('admin')->name('admin.')->middleware(['auth:sanctum', 'active'])->group(function (): void {

    Route::get('settings', [SettingController::class, 'show'])
        ->middleware('permission:settings.view')
        ->name('settings.show');

    Route::put('settings', [SettingController::class, 'update'])
        ->middleware('permission:settings.update')
        ->name('settings.update');

    Route::post('settings/assets/{asset}', SettingAssetController::class)
        ->middleware('permission:settings.update')
        ->whereIn('asset', array_keys(SettingAssetController::ASSETS))
        ->name('settings.assets.store');

    Route::post('media', [MediaController::class, 'store'])
        ->middleware('permission:media.upload')
        ->name('media.store');

    Route::delete('media/{media}', [MediaController::class, 'destroy'])
        ->middleware('permission:media.delete')
        ->whereNumber('media')
        ->name('media.destroy');

    /*
     * Catalogue.
     */
    Route::get('brands', [BrandController::class, 'index'])
        ->middleware('permission:brands.view')
        ->name('brands.index');

    Route::get('brands/{brand}', [BrandController::class, 'show'])
        ->middleware('permission:brands.view')
        ->whereNumber('brand')
        ->name('brands.show');

    Route::post('brands', [BrandController::class, 'store'])
        ->middleware('permission:brands.create')
        ->name('brands.store');

    Route::put('brands/{brand}', [BrandController::class, 'update'])
        ->middleware('permission:brands.update')
        ->whereNumber('brand')
        ->name('brands.update');

    Route::delete('brands/{brand}', [BrandController::class, 'destroy'])
        ->middleware('permission:brands.delete')
        ->whereNumber('brand')
        ->name('brands.destroy');

    Route::get('categories', [CategoryController::class, 'index'])
        ->middleware('permission:categories.view')
        ->name('categories.index');

    Route::get('categories/{category}', [CategoryController::class, 'show'])
        ->middleware('permission:categories.view')
        ->whereNumber('category')
        ->name('categories.show');

    Route::post('categories', [CategoryController::class, 'store'])
        ->middleware('permission:categories.create')
        ->name('categories.store');

    Route::put('categories/{category}', [CategoryController::class, 'update'])
        ->middleware('permission:categories.update')
        ->whereNumber('category')
        ->name('categories.update');

    Route::put('categories/{category}/move', [CategoryController::class, 'move'])
        ->middleware('permission:categories.update')
        ->whereNumber('category')
        ->name('categories.move');

    Route::delete('categories/{category}', [CategoryController::class, 'destroy'])
        ->middleware('permission:categories.delete')
        ->whereNumber('category')
        ->name('categories.destroy');

    Route::get('option-types', [OptionTypeController::class, 'index'])
        ->middleware('permission:products.view')
        ->name('option-types.index');

    Route::post('option-types', [OptionTypeController::class, 'store'])
        ->middleware('permission:products.update')
        ->name('option-types.store');

    Route::put('option-types/{optionType}', [OptionTypeController::class, 'update'])
        ->middleware('permission:products.update')
        ->whereNumber('optionType')
        ->name('option-types.update');

    Route::delete('option-types/{optionType}', [OptionTypeController::class, 'destroy'])
        ->middleware('permission:products.update')
        ->whereNumber('optionType')
        ->name('option-types.destroy');

    Route::get('products', [ProductController::class, 'index'])
        ->middleware('permission:products.view')
        ->name('products.index');

    Route::get('products/{product}', [ProductController::class, 'show'])
        ->middleware('permission:products.view')
        ->whereNumber('product')
        ->name('products.show');

    Route::post('products', [ProductController::class, 'store'])
        ->middleware('permission:products.create')
        ->name('products.store');

    Route::put('products/{product}', [ProductController::class, 'update'])
        ->middleware('permission:products.update')
        ->whereNumber('product')
        ->name('products.update');

    Route::patch('products/{product}/status', [ProductController::class, 'updateStatus'])
        ->middleware('permission:products.update')
        ->whereNumber('product')
        ->name('products.status');

    Route::post('products/{product}/duplicate', [ProductController::class, 'duplicate'])
        ->middleware('permission:products.create')
        ->whereNumber('product')
        ->name('products.duplicate');

    Route::put('products/{product}/links', [ProductController::class, 'updateLinks'])
        ->middleware('permission:products.update')
        ->whereNumber('product')
        ->name('products.links');

    Route::delete('products/{product}', [ProductController::class, 'destroy'])
        ->middleware('permission:products.delete')
        ->whereNumber('product')
        ->name('products.destroy');

    // No clash with `products/{product}` above: it only matches numbers.
    Route::post('products/bulk', ProductBulkController::class)
        ->middleware('permission:products.update')
        ->name('products.bulk');

    Route::post('products/images/bulk', [ProductImageController::class, 'bulk'])
        ->middleware(['permission:products.update', 'permission:media.upload'])
        ->name('products.images.bulk');

    Route::get('products/export', [ProductTransferController::class, 'export'])
        ->middleware('permission:products.export')
        ->name('products.export');

    Route::post('product-imports', [ProductTransferController::class, 'import'])
        ->middleware('permission:products.import')
        ->name('product-imports.store');

    Route::get('product-imports/template', [ProductTransferController::class, 'template'])
        ->middleware('permission:products.import')
        ->name('product-imports.template');

    Route::get('product-imports/{productImport}', [ProductTransferController::class, 'showImport'])
        ->middleware('permission:products.import')
        ->whereNumber('productImport')
        ->name('product-imports.show');

    /*
     * Inventory.
     */
    Route::get('inventory', [InventoryController::class, 'index'])
        ->middleware('permission:inventory.view')
        ->name('inventory.index');

    Route::get('inventory/summary', [InventoryController::class, 'summary'])
        ->middleware('permission:inventory.view')
        ->name('inventory.summary');

    Route::get('inventory/movements', [InventoryController::class, 'movements'])
        ->middleware('permission:inventory.view')
        ->name('inventory.movements');

    Route::post('inventory/adjustments', [InventoryController::class, 'adjust'])
        ->middleware('permission:inventory.adjust')
        ->name('inventory.adjust');

    Route::get('inventory/purchases', [PurchaseController::class, 'index'])
        ->middleware('permission:inventory.view')
        ->name('inventory.purchases.index');

    Route::get('inventory/purchases/{purchase}', [PurchaseController::class, 'show'])
        ->middleware('permission:inventory.view')
        ->whereNumber('purchase')
        ->name('inventory.purchases.show');

    Route::post('inventory/purchases', [PurchaseController::class, 'store'])
        ->middleware('permission:inventory.receive')
        ->name('inventory.purchases.store');

    /*
     * Delivery, discounts and sales.
     */
    Route::get('shipping-zones', [ShippingZoneController::class, 'index'])
        ->middleware('permission:shipping.view')
        ->name('shipping-zones.index');

    Route::get('shipping-zones/{shippingZone}', [ShippingZoneController::class, 'show'])
        ->middleware('permission:shipping.view')
        ->whereNumber('shippingZone')
        ->name('shipping-zones.show');

    Route::post('shipping-zones', [ShippingZoneController::class, 'store'])
        ->middleware('permission:shipping.update')
        ->name('shipping-zones.store');

    Route::put('shipping-zones/{shippingZone}', [ShippingZoneController::class, 'update'])
        ->middleware('permission:shipping.update')
        ->whereNumber('shippingZone')
        ->name('shipping-zones.update');

    Route::delete('shipping-zones/{shippingZone}', [ShippingZoneController::class, 'destroy'])
        ->middleware('permission:shipping.update')
        ->whereNumber('shippingZone')
        ->name('shipping-zones.destroy');

    Route::get('coupons', [CouponController::class, 'index'])
        ->middleware('permission:discounts.view')
        ->name('coupons.index');

    Route::get('coupons/{coupon}', [CouponController::class, 'show'])
        ->middleware('permission:discounts.view')
        ->whereNumber('coupon')
        ->name('coupons.show');

    Route::post('coupons', [CouponController::class, 'store'])
        ->middleware('permission:discounts.create')
        ->name('coupons.store');

    Route::put('coupons/{coupon}', [CouponController::class, 'update'])
        ->middleware('permission:discounts.update')
        ->whereNumber('coupon')
        ->name('coupons.update');

    Route::delete('coupons/{coupon}', [CouponController::class, 'destroy'])
        ->middleware('permission:discounts.delete')
        ->whereNumber('coupon')
        ->name('coupons.destroy');

    Route::get('flash-sales', [FlashSaleController::class, 'index'])
        ->middleware('permission:discounts.view')
        ->name('flash-sales.index');

    Route::get('flash-sales/{flashSale}', [FlashSaleController::class, 'show'])
        ->middleware('permission:discounts.view')
        ->whereNumber('flashSale')
        ->name('flash-sales.show');

    Route::post('flash-sales', [FlashSaleController::class, 'store'])
        ->middleware('permission:discounts.create')
        ->name('flash-sales.store');

    Route::put('flash-sales/{flashSale}', [FlashSaleController::class, 'update'])
        ->middleware('permission:discounts.update')
        ->whereNumber('flashSale')
        ->name('flash-sales.update');

    Route::delete('flash-sales/{flashSale}', [FlashSaleController::class, 'destroy'])
        ->middleware('permission:discounts.delete')
        ->whereNumber('flashSale')
        ->name('flash-sales.destroy');

    /*
     * Couriers. Their keys and settings need `couriers.view` / `couriers.update`;
     * choosing one to ship with, and its place lists, need only `orders.fulfil`
     * and never show a key.
     */
    Route::get('couriers', [CourierController::class, 'index'])
        ->middleware('permission:couriers.view')
        ->name('couriers.index');

    Route::get('couriers/available', [CourierController::class, 'available'])
        ->middleware('permission:orders.fulfil')
        ->name('couriers.available');

    Route::put('couriers/{courier}', [CourierController::class, 'update'])
        ->middleware('permission:couriers.update')
        ->whereIn('courier', array_column(CourierName::cases(), 'value'))
        ->name('couriers.update');

    Route::post('couriers/{courier}/check', [CourierController::class, 'check'])
        ->middleware('permission:couriers.update')
        ->whereIn('courier', array_column(CourierName::cases(), 'value'))
        ->name('couriers.check');

    Route::get('couriers/{courier}/stores', [CourierController::class, 'stores'])
        ->middleware('permission:couriers.view')
        ->whereIn('courier', array_column(CourierName::cases(), 'value'))
        ->name('couriers.stores');

    Route::get('couriers/{courier}/areas', [CourierController::class, 'areas'])
        ->middleware('permission:orders.fulfil')
        ->whereIn('courier', array_column(CourierName::cases(), 'value'))
        ->name('couriers.areas');

    /*
     * Orders. Reading them needs `orders.view`; moving one on needs whichever
     * permission that step calls for, which the controller checks against the
     * status being moved to.
     */
    Route::get('orders', [AdminOrderController::class, 'index'])
        ->middleware('permission:orders.view')
        ->name('orders.index');

    Route::get('orders/summary', [AdminOrderController::class, 'summary'])
        ->middleware('permission:orders.view')
        ->name('orders.summary');

    // Orders staff take by phone, Facebook or WhatsApp, placed for the
    // customer. Before orders/{order}, which would otherwise take "variants".
    Route::get('orders/variants', [StaffOrderController::class, 'variants'])
        ->middleware('permission:orders.create')
        ->name('orders.variants');

    Route::post('orders/quote', [StaffOrderController::class, 'quote'])
        ->middleware('permission:orders.create')
        ->name('orders.quote');

    Route::post('orders', [StaffOrderController::class, 'store'])
        ->middleware('permission:orders.create')
        ->name('orders.store');

    Route::get('orders/{order}', [AdminOrderController::class, 'show'])
        ->middleware('permission:orders.view')
        ->whereNumber('order')
        ->name('orders.show');

    Route::post('orders/{order}/status', [AdminOrderController::class, 'updateStatus'])
        ->middleware('permission:orders.view')
        ->whereNumber('order')
        ->name('orders.status');

    Route::post('orders/{order}/payment', [AdminOrderController::class, 'markPaid'])
        ->middleware('permission:orders.update')
        ->whereNumber('order')
        ->name('orders.payment');

    // Where it goes, when the customer rings with a new address.
    Route::patch('orders/{order}/address', [AdminOrderController::class, 'updateAddress'])
        ->middleware('permission:orders.update')
        ->whereNumber('order')
        ->name('orders.address');

    /*
     * The shipment screen's scanners: the invoice barcode carries the order
     * number. Shipping needs `orders.fulfil`; a return `orders.refund`, as
     * every return does.
     */
    Route::post('shipments/scan', [ShipmentScanController::class, 'shipping'])
        ->middleware('permission:orders.fulfil')
        ->name('shipments.scan');

    Route::post('returns/scan', [ShipmentScanController::class, 'returning'])
        ->middleware('permission:orders.refund')
        ->name('returns.scan');

    Route::post('orders/{order}/shipment', [ShipmentController::class, 'store'])
        ->middleware('permission:orders.fulfil')
        ->whereNumber('order')
        ->name('orders.shipment.store');

    Route::post('orders/{order}/shipment/sync', [ShipmentController::class, 'sync'])
        ->middleware('permission:orders.fulfil')
        ->whereNumber('order')
        ->name('orders.shipment.sync');

    Route::get('orders/{order}/fraud-check', [FraudCheckController::class, 'show'])
        ->middleware('permission:fraud.view')
        ->whereNumber('order')
        ->name('orders.fraud-check.show');

    Route::post('orders/{order}/fraud-check/provider', [FraudCheckController::class, 'provider'])
        ->middleware('permission:fraud.view')
        ->whereNumber('order')
        ->name('orders.fraud-check.provider');

    Route::post('orders/invoices', [AdminOrderController::class, 'invoices'])
        ->middleware('permission:orders.view')
        ->name('orders.invoices');

    Route::get('orders/{order}/invoice', [AdminOrderController::class, 'invoice'])
        ->middleware('permission:orders.view')
        ->whereNumber('order')
        ->name('orders.invoice');

    Route::get('orders/{order}/refunds', [RefundController::class, 'index'])
        ->middleware('permission:orders.view')
        ->whereNumber('order')
        ->name('orders.refunds.index');

    Route::post('orders/{order}/refunds', [RefundController::class, 'store'])
        ->middleware('permission:orders.refund')
        ->whereNumber('order')
        ->name('orders.refunds.store');

    /*
     * Reviews. Reading the queue needs `reviews.view`, every decision
     * `reviews.moderate`, and removing one outright `reviews.delete`.
     */
    Route::get('reviews', [AdminReviewController::class, 'index'])
        ->middleware('permission:reviews.view')
        ->name('reviews.index');

    Route::post('reviews', [AdminReviewController::class, 'store'])
        ->middleware('permission:reviews.create')
        ->name('reviews.store');

    Route::get('reviews/{review}', [AdminReviewController::class, 'show'])
        ->middleware('permission:reviews.view')
        ->whereNumber('review')
        ->name('reviews.show');

    Route::post('reviews/{review}/approve', [AdminReviewController::class, 'approve'])
        ->middleware('permission:reviews.moderate')
        ->whereNumber('review')
        ->name('reviews.approve');

    Route::post('reviews/{review}/reject', [AdminReviewController::class, 'reject'])
        ->middleware('permission:reviews.moderate')
        ->whereNumber('review')
        ->name('reviews.reject');

    Route::post('reviews/{review}/hide', [AdminReviewController::class, 'hide'])
        ->middleware('permission:reviews.moderate')
        ->whereNumber('review')
        ->name('reviews.hide');

    Route::delete('reviews/{review}/hide', [AdminReviewController::class, 'unhide'])
        ->middleware('permission:reviews.moderate')
        ->whereNumber('review')
        ->name('reviews.unhide');

    Route::post('reviews/{review}/feature', [AdminReviewController::class, 'feature'])
        ->middleware('permission:reviews.moderate')
        ->whereNumber('review')
        ->name('reviews.feature');

    Route::delete('reviews/{review}/feature', [AdminReviewController::class, 'unfeature'])
        ->middleware('permission:reviews.moderate')
        ->whereNumber('review')
        ->name('reviews.unfeature');

    Route::put('reviews/{review}', [AdminReviewController::class, 'update'])
        ->middleware('permission:reviews.moderate')
        ->whereNumber('review')
        ->name('reviews.update');

    Route::delete('reviews/{review}', [AdminReviewController::class, 'destroy'])
        ->middleware('permission:reviews.delete')
        ->whereNumber('review')
        ->name('reviews.destroy');

    /*
     * The home page and its banners.
     */
    Route::get('home-sections', [HomeSectionController::class, 'index'])
        ->middleware('permission:storefront.view')
        ->name('home-sections.index');

    Route::get('home-sections/types', [HomeSectionController::class, 'types'])
        ->middleware('permission:storefront.view')
        ->name('home-sections.types');

    Route::get('home-sections/{homeSection}', [HomeSectionController::class, 'show'])
        ->middleware('permission:storefront.view')
        ->whereNumber('homeSection')
        ->name('home-sections.show');

    Route::post('home-sections', [HomeSectionController::class, 'store'])
        ->middleware('permission:storefront.update')
        ->name('home-sections.store');

    Route::put('home-sections/reorder', [HomeSectionController::class, 'reorder'])
        ->middleware('permission:storefront.update')
        ->name('home-sections.reorder');

    Route::put('home-sections/{homeSection}', [HomeSectionController::class, 'update'])
        ->middleware('permission:storefront.update')
        ->whereNumber('homeSection')
        ->name('home-sections.update');

    Route::delete('home-sections/{homeSection}', [HomeSectionController::class, 'destroy'])
        ->middleware('permission:storefront.update')
        ->whereNumber('homeSection')
        ->name('home-sections.destroy');

    Route::get('banners', [BannerController::class, 'index'])
        ->middleware('permission:storefront.view')
        ->name('banners.index');

    Route::post('banners', [BannerController::class, 'store'])
        ->middleware('permission:storefront.update')
        ->name('banners.store');

    Route::put('banners/{banner}', [BannerController::class, 'update'])
        ->middleware('permission:storefront.update')
        ->whereNumber('banner')
        ->name('banners.update');

    Route::delete('banners/{banner}', [BannerController::class, 'destroy'])
        ->middleware('permission:storefront.update')
        ->whereNumber('banner')
        ->name('banners.destroy');

    /*
     * Pages, questions and the contact form's inbox.
     */
    Route::get('pages', [AdminPageController::class, 'index'])
        ->middleware('permission:content.view')
        ->name('pages.index');

    Route::get('pages/{page}', [AdminPageController::class, 'show'])
        ->middleware('permission:content.view')
        ->whereNumber('page')
        ->name('pages.show');

    Route::post('pages', [AdminPageController::class, 'store'])
        ->middleware('permission:content.create')
        ->name('pages.store');

    Route::put('pages/{page}', [AdminPageController::class, 'update'])
        ->middleware('permission:content.update')
        ->whereNumber('page')
        ->name('pages.update');

    Route::delete('pages/{page}', [AdminPageController::class, 'destroy'])
        ->middleware('permission:content.delete')
        ->whereNumber('page')
        ->name('pages.destroy');

    Route::get('faqs', [AdminFaqController::class, 'index'])
        ->middleware('permission:content.view')
        ->name('faqs.index');

    Route::post('faqs', [AdminFaqController::class, 'store'])
        ->middleware('permission:content.create')
        ->name('faqs.store');

    Route::put('faqs/{faq}', [AdminFaqController::class, 'update'])
        ->middleware('permission:content.update')
        ->whereNumber('faq')
        ->name('faqs.update');

    Route::delete('faqs/{faq}', [AdminFaqController::class, 'destroy'])
        ->middleware('permission:content.delete')
        ->whereNumber('faq')
        ->name('faqs.destroy');

    Route::get('contact-messages', [AdminContactMessageController::class, 'index'])
        ->middleware('permission:content.view')
        ->name('contact-messages.index');

    Route::get('contact-messages/{contactMessage}', [AdminContactMessageController::class, 'show'])
        ->middleware('permission:content.view')
        ->whereNumber('contactMessage')
        ->name('contact-messages.show');

    Route::post('contact-messages/{contactMessage}/replied', [AdminContactMessageController::class, 'markReplied'])
        ->middleware('permission:content.update')
        ->whereNumber('contactMessage')
        ->name('contact-messages.replied');

    Route::delete('contact-messages/{contactMessage}', [AdminContactMessageController::class, 'destroy'])
        ->middleware('permission:content.delete')
        ->whereNumber('contactMessage')
        ->name('contact-messages.destroy');

    /*
     * The mailing list.
     */
    Route::get('newsletter/subscribers', [AdminNewsletterController::class, 'subscribers'])
        ->middleware('permission:marketing.view')
        ->name('newsletter.subscribers');

    Route::get('newsletter/campaigns', [AdminNewsletterController::class, 'campaigns'])
        ->middleware('permission:marketing.view')
        ->name('newsletter.campaigns.index');

    Route::get('newsletter/campaigns/{campaign}', [AdminNewsletterController::class, 'show'])
        ->middleware('permission:marketing.view')
        ->whereNumber('campaign')
        ->name('newsletter.campaigns.show');

    Route::post('newsletter/campaigns', [AdminNewsletterController::class, 'store'])
        ->middleware('permission:marketing.update')
        ->name('newsletter.campaigns.store');

    Route::put('newsletter/campaigns/{campaign}', [AdminNewsletterController::class, 'update'])
        ->middleware('permission:marketing.update')
        ->whereNumber('campaign')
        ->name('newsletter.campaigns.update');

    Route::post('newsletter/campaigns/{campaign}/send', [AdminNewsletterController::class, 'send'])
        ->middleware('permission:marketing.update')
        ->whereNumber('campaign')
        ->name('newsletter.campaigns.send');

    Route::delete('newsletter/campaigns/{campaign}', [AdminNewsletterController::class, 'destroy'])
        ->middleware('permission:marketing.update')
        ->whereNumber('campaign')
        ->name('newsletter.campaigns.destroy');

    /*
     * The dashboard, the reports, the log and the customer list.
     */
    Route::get('dashboard', DashboardController::class)
        ->middleware('permission:dashboard.view')
        ->name('dashboard');

    Route::get('reports', [ReportController::class, 'types'])
        ->middleware('permission:reports.view')
        ->name('reports.types');

    Route::get('report-exports', [ReportController::class, 'exports'])
        ->middleware('permission:reports.export')
        ->name('reports.exports.index');

    Route::get('report-exports/{reportExport}/download', [ReportController::class, 'download'])
        ->middleware('permission:reports.export')
        ->whereNumber('reportExport')
        ->name('reports.exports.download');

    Route::get('reports/{type}', [ReportController::class, 'show'])
        ->middleware('permission:reports.view')
        ->name('reports.show');

    Route::post('reports/{type}/exports', [ReportController::class, 'export'])
        ->middleware('permission:reports.export')
        ->name('reports.exports.store');

    /*
     * Fraud protection: checking a mobile number by hand, the fraud-check
     * service's key, and the phone numbers and IP addresses staff have
     * blocked or trusted. The order
     * settings themselves are store settings.
     */
    Route::get('fraud-check', [FraudCheckController::class, 'lookup'])
        ->middleware('permission:fraud.view')
        ->name('fraud-check.lookup');

    Route::get('fraud-providers', [FraudProviderController::class, 'index'])
        ->middleware('permission:fraud.view')
        ->name('fraud-providers.index');

    Route::put('fraud-providers/{provider}', [FraudProviderController::class, 'update'])
        ->middleware('permission:fraud.update')
        ->whereIn('provider', array_column(FraudProviderName::cases(), 'value'))
        ->name('fraud-providers.update');

    Route::get('contact-rules', [ContactRuleController::class, 'index'])
        ->middleware('permission:fraud.view')
        ->name('contact-rules.index');

    Route::post('contact-rules', [ContactRuleController::class, 'store'])
        ->middleware('permission:fraud.update')
        ->name('contact-rules.store');

    Route::delete('contact-rules/{rule}', [ContactRuleController::class, 'destroy'])
        ->middleware('permission:fraud.update')
        ->whereNumber('rule')
        ->name('contact-rules.destroy');

    /*
     * Business applications from the wholesale form. The documents are
     * served only from here, to staff with `business-applications.view`.
     */
    Route::get('business-applications', [AdminBusinessApplicationController::class, 'index'])
        ->middleware('permission:business-applications.view')
        ->name('business-applications.index');

    Route::get('business-applications/{application}', [AdminBusinessApplicationController::class, 'show'])
        ->middleware('permission:business-applications.view')
        ->whereNumber('application')
        ->name('business-applications.show');

    Route::get('business-applications/{application}/documents/{document}', [AdminBusinessApplicationController::class, 'document'])
        ->middleware('permission:business-applications.view')
        ->whereNumber(['application', 'document'])
        ->name('business-applications.documents.show');

    Route::put('business-applications/{application}', [AdminBusinessApplicationController::class, 'update'])
        ->middleware('permission:business-applications.update')
        ->whereNumber('application')
        ->name('business-applications.update');

    Route::delete('business-applications/{application}', [AdminBusinessApplicationController::class, 'destroy'])
        ->middleware('permission:business-applications.delete')
        ->whereNumber('application')
        ->name('business-applications.destroy');

    /*
     * The accounting page: one endpoint per part of the page, and the
     * expenses that net profit is worked out from.
     */
    Route::prefix('accounting')->name('accounting.')->group(function (): void {
        Route::get('summary', [AccountingController::class, 'summary'])
            ->middleware('permission:accounting.view')
            ->name('summary');

        Route::get('timeline', [AccountingController::class, 'timeline'])
            ->middleware('permission:accounting.view')
            ->name('timeline');

        Route::get('breakdown', [AccountingController::class, 'breakdown'])
            ->middleware('permission:accounting.view')
            ->name('breakdown');

        Route::get('cash', [AccountingController::class, 'cash'])
            ->middleware('permission:accounting.view')
            ->name('cash');

        Route::get('stock', [AccountingController::class, 'stock'])
            ->middleware('permission:accounting.view')
            ->name('stock');

        Route::get('profit-and-loss', [AccountingController::class, 'profitAndLoss'])
            ->middleware('permission:accounting.view')
            ->name('profit-and-loss');

        Route::get('expenses', [ExpenseController::class, 'index'])
            ->middleware('permission:accounting.view')
            ->name('expenses.index');

        Route::get('expenses/{expense}', [ExpenseController::class, 'show'])
            ->middleware('permission:accounting.view')
            ->whereNumber('expense')
            ->name('expenses.show');

        Route::post('expenses', [ExpenseController::class, 'store'])
            ->middleware('permission:accounting.create')
            ->name('expenses.store');

        Route::put('expenses/{expense}', [ExpenseController::class, 'update'])
            ->middleware('permission:accounting.update')
            ->whereNumber('expense')
            ->name('expenses.update');

        Route::delete('expenses/{expense}', [ExpenseController::class, 'destroy'])
            ->middleware('permission:accounting.delete')
            ->whereNumber('expense')
            ->name('expenses.destroy');

        Route::get('expense-categories', [ExpenseCategoryController::class, 'index'])
            ->middleware('permission:accounting.view')
            ->name('expense-categories.index');

        Route::post('expense-categories', [ExpenseCategoryController::class, 'store'])
            ->middleware('permission:accounting.create')
            ->name('expense-categories.store');

        Route::put('expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'update'])
            ->middleware('permission:accounting.update')
            ->whereNumber('expenseCategory')
            ->name('expense-categories.update');

        Route::delete('expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'destroy'])
            ->middleware('permission:accounting.delete')
            ->whereNumber('expenseCategory')
            ->name('expense-categories.destroy');
    });

    Route::get('incomplete-orders', [AdminIncompleteOrderController::class, 'index'])
        ->middleware('permission:incomplete-orders.view')
        ->name('incomplete-orders.index');

    Route::get('incomplete-orders/{incompleteOrder}', [AdminIncompleteOrderController::class, 'show'])
        ->middleware('permission:incomplete-orders.view')
        ->whereNumber('incompleteOrder')
        ->name('incomplete-orders.show');

    Route::patch('incomplete-orders/{incompleteOrder}', [AdminIncompleteOrderController::class, 'update'])
        ->middleware('permission:incomplete-orders.update')
        ->whereNumber('incompleteOrder')
        ->name('incomplete-orders.update');

    Route::post('incomplete-orders/{incompleteOrder}/complete', [AdminIncompleteOrderController::class, 'complete'])
        ->middleware('permission:incomplete-orders.update')
        ->whereNumber('incompleteOrder')
        ->name('incomplete-orders.complete');

    Route::get('activity-log', [ActivityLogController::class, 'index'])
        ->middleware('permission:activity-log.view')
        ->name('activity-log.index');

    Route::get('activity-log/{type}/{id}', [ActivityLogController::class, 'forSubject'])
        ->middleware('permission:activity-log.view')
        ->whereNumber('id')
        ->name('activity-log.subject');

    Route::get('customers', [CustomerController::class, 'index'])
        ->middleware('permission:customers.view')
        ->name('customers.index');

    Route::get('customers/{customer}', [CustomerController::class, 'show'])
        ->middleware('permission:customers.view')
        ->whereNumber('customer')
        ->name('customers.show');

    Route::put('customers/{customer}', [CustomerController::class, 'update'])
        ->middleware('permission:customers.update')
        ->whereNumber('customer')
        ->name('customers.update');

    Route::delete('customers/{customer}', [CustomerController::class, 'destroy'])
        ->middleware('permission:customers.delete')
        ->whereNumber('customer')
        ->name('customers.destroy');
});
