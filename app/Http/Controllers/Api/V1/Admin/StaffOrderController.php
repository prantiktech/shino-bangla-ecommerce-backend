<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\QuoteStaffOrderRequest;
use App\Http\Requests\Api\V1\Admin\StoreStaffOrderRequest;
use App\Http\Resources\Api\V1\Admin\OrderResource;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Models\ProductVariant;
use App\Services\Catalog\ProductCatalog;
use App\Services\Checkout\QuotePresenter;
use App\Services\Orders\StaffOrderService;
use App\Services\Pricing\PricingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Orders staff take by phone, Facebook or WhatsApp and place for the customer
 * from the orders screen. Everything here needs `orders.create`.
 *
 * The screen searches for products, asks for the totals as the order takes
 * shape, then places it; see {@see StaffOrderService}.
 */
class StaffOrderController extends Controller
{
    public function __construct(
        protected StaffOrderService $orders,
        protected QuotePresenter $quotes,
        protected PricingService $pricing,
        protected ProductCatalog $catalog,
    ) {}

    /**
     * Products that can be ordered, for the product search: up to 20 variants
     * on sale whose product name or SKU matches `q`, each with today's price
     * and the stock left.
     */
    public function variants(Request $request): CatalogArrayResource
    {
        $query = ProductVariant::query()
            ->where('is_active', true)
            ->whereIn('product_id', $this->catalog->visible()->select('id'))
            ->with(['product' => static fn ($product) => $product->select(['id', 'name', 'slug', 'category_id'])->with('mainImage'), 'optionValues.image', 'image']);

        if ($request->filled('q')) {
            $term = '%'.addcslashes(trim($request->string('q')->toString()), '%_\\').'%';
            $query->where(fn (Builder $query) => $query
                ->where('sku', 'like', $term)
                ->orWhereIn('product_id', $this->catalog->visible()->where('name', 'like', $term)->select('id')));
        }

        $variants = $query->orderBy('product_id')->orderBy('id')->limit(20)->get();
        $prices = $this->pricing->quoteMany(null, $variants);

        return new CatalogArrayResource($variants->map(static fn (ProductVariant $variant): array => [
            'variant_id' => $variant->id,
            'product_id' => $variant->product_id,
            'name' => $variant->product->name ?? $variant->sku,
            'label' => $variant->optionLabel(),
            'sku' => $variant->sku,
            'image' => self::picture($variant),
            'price' => $prices[$variant->id]->unitPrice,
            'compare_at' => $prices[$variant->id]->compareAt,
            'stock' => $variant->stock,
            'min_order_qty' => max(1, $variant->min_order_qty),
            'max_order_qty' => $variant->max_order_qty,
        ])->values()->all());
    }

    /**
     * What the order comes to so far, and whose account it will go to.
     *
     * Quantities beyond the stock are priced rather than refused, so staff
     * see the total while they sort it out; each line carries `stock` and the
     * quantities allowed. Placing the order checks them.
     */
    public function quote(QuoteStaffOrderRequest $request): CatalogArrayResource
    {
        /** @var list<array{variant_id: int, quantity: int}> $items */
        $items = $request->validated('items');
        $phone = $request->filled('phone') ? $request->string('phone')->toString() : null;
        $email = $request->filled('email') ? $request->string('email')->toString() : null;
        $customer = $this->orders->customerFor($phone, $email);
        $lines = $this->orders->lines($items, checkQuantities: false);

        $quote = $this->quotes->present(
            $lines,
            $customer,
            $request->filled('coupon_code') ? $request->string('coupon_code')->toString() : null,
            $request->filled('district_id') ? $request->integer('district_id') : null,
            $customer->phone ?? $phone,
            $request->filled('shipping_charge') ? $request->integer('shipping_charge') : null,
        );

        $variants = [];

        foreach ($lines as $line) {
            $variants[$line['variant']->id] = $line['variant'];
        }

        /** @var list<array<string, mixed>> $quoted */
        $quoted = $quote['items'];
        (new EloquentCollection(array_values($variants)))->load(['image', 'optionValues.image']);

        $quote['items'] = array_map(static fn (array $item): array => [
            ...$item,
            'image' => self::picture($variants[$item['variant_id']]),
            'stock' => $variants[$item['variant_id']]->stock,
            'min_order_qty' => max(1, $variants[$item['variant_id']]->min_order_qty),
            'max_order_qty' => $variants[$item['variant_id']]->max_order_qty,
        ], $quoted);

        // Staff cannot take a card payment for the customer: only the ways
        // of paying that happen outside the website are offered.
        /** @var list<array{method: string, label: string, is_online: bool, instructions: string|null}> $methods */
        $methods = $quote['payment_methods'];
        $quote['payment_methods'] = array_values(array_filter($methods, static fn (array $method): bool => ! $method['is_online']));

        $quote['customer'] = $customer === null ? null : [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'email' => $customer->email,
            'is_active' => $customer->is_active,
        ];

        return new CatalogArrayResource($quote);
    }

    /**
     * The variant's own picture, else its colour's, else the product's - the
     * small size, as the screen shows it as a thumbnail.
     */
    protected static function picture(ProductVariant $variant): ?string
    {
        $media = $variant->image ?? $variant->optionValues->first()->image ?? $variant->product?->mainImage;

        return $media === null ? null : ($media->sizes['thumb'] ?? $media->url);
    }

    /**
     * Place the order for the customer. It goes on their account when the
     * mobile number or email is theirs, and is a guest order otherwise.
     */
    public function store(StoreStaffOrderRequest $request): JsonResponse
    {
        $order = $this->orders->place($request->validated(), $this->authenticatedUser($request), $request->idempotencyKey());

        return (new OrderResource($order->refresh()->load(['items', 'history.user:id,name', 'payments', 'shipment.bookedBy:id,name'])))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
