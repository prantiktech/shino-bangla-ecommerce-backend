<?php

namespace App\Services\Orders;

use App\Enums\OrderSource;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RoleName;
use App\Exceptions\ApiException;
use App\Exceptions\EmptyCartException;
use App\Exceptions\VariantUnavailableException;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Auth\IdentifierNormalizer;
use App\Services\Cart\CartService;
use App\Services\Checkout\DraftBuilder;
use App\Services\Checkout\OrderDraft;
use App\Services\Checkout\PlaceOrder;
use App\Services\Checkout\QuoteBuilder;
use App\Services\Fraud\OrderGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Orders staff take outside the website - by phone, Facebook or WhatsApp -
 * and enter from the admin panel for the customer.
 *
 * They are placed exactly as the customer's own would be: today's prices, the
 * district's delivery charge (unless staff agreed another), stock held, the
 * coupon counted, the customer told. What differs is who placed it - kept on
 * the order as `placed_by` - and that only a blocked number is refused: the
 * repeat-order, delivery-history and phone-code checks are for orders nobody
 * has spoken to.
 */
class StaffOrderService
{
    public function __construct(
        protected CartService $carts,
        protected DraftBuilder $drafts,
        protected OrderGuard $guard,
        protected PlaceOrder $orders,
        protected QuoteBuilder $quotes,
        protected OrderStatusService $statuses,
        protected IdentifierNormalizer $identifiers,
    ) {}

    /**
     * The registered customer the order belongs to: the account with this
     * mobile number, or failing that this email address. Staff accounts never
     * match, so an order is not filed under a colleague. A blocked customer
     * still matches - and is then refused, as they would be on the website.
     */
    public function customerFor(?string $phone, ?string $email): ?User
    {
        foreach ([$phone, $email] as $value) {
            $identifier = is_string($value) && trim($value) !== '' ? $this->identifiers->normalize($value) : null;

            if ($identifier === null) {
                continue;
            }

            $customer = $this->customers()->where($identifier->column(), $identifier->value)->first();

            if ($customer instanceof User) {
                return $customer;
            }
        }

        return null;
    }

    /**
     * The products as priceable lines, checked the way the cart checks them:
     * on sale, in stock, and within the quantities the variant allows. The
     * same variant sent twice is one line with both quantities.
     *
     * @param  list<array{variant_id: int, quantity: int}>  $items
     * @return list<array{variant: ProductVariant, quantity: int}>
     *
     * @throws EmptyCartException|VariantUnavailableException|ApiException
     */
    public function lines(array $items, bool $checkQuantities = true): array
    {
        $quantities = [];

        foreach ($items as $item) {
            $quantities[$item['variant_id']] = ($quantities[$item['variant_id']] ?? 0) + $item['quantity'];
        }

        if ($quantities === []) {
            throw new EmptyCartException;
        }

        $onSale = $this->carts->visibleVariantIds(array_keys($quantities));

        $variants = ProductVariant::query()
            ->whereKey($onSale)
            ->with(['product' => static fn ($query) => $query->with('mainImage'), 'optionValues'])
            ->get()
            ->keyBy('id');

        $lines = [];

        foreach ($quantities as $variantId => $quantity) {
            $variant = $variants->get($variantId);

            if (! $variant instanceof ProductVariant) {
                throw new VariantUnavailableException('One of the products is no longer on sale. Remove it and try again.');
            }

            if ($checkQuantities) {
                $this->carts->assertBuyable($variant, $quantity);
            }

            $lines[] = ['variant' => $variant, 'quantity' => $quantity];
        }

        return $lines;
    }

    /**
     * Place the order for the customer and, when they have already paid,
     * record the payment - which, as on the order screen, confirms it.
     *
     * @param  array<string, mixed>  $data  validated {@see \App\Http\Requests\Api\V1\Admin\StoreStaffOrderRequest} input
     *
     * @throws ValidationException|ApiException
     */
    public function place(array $data, User $actor, ?string $idempotencyKey): Order
    {
        /** @var list<array{variant_id: int, quantity: int}> $items */
        $items = $data['items'];
        $phone = (string) $data['phone'];
        $email = is_string($data['email'] ?? null) && trim($data['email']) !== '' ? $data['email'] : null;
        $customer = $this->customerFor($phone, $email);

        /** @var array<string, mixed> $address */
        $address = $data['address'];
        $shipping = $this->drafts->snapshot([...$address, 'name' => $data['name'], 'phone' => $phone]);
        $districtId = (int) $address['district_id'];
        $shippingCharge = isset($data['shipping_charge']) ? (int) $data['shipping_charge'] : null;
        $couponCode = is_string($data['coupon_code'] ?? null) && $data['coupon_code'] !== '' ? $data['coupon_code'] : null;
        $payment = PaymentStatus::tryFrom((string) ($data['payment_status'] ?? '')) ?? PaymentStatus::Unpaid;
        $amount = isset($data['amount']) ? (int) $data['amount'] : null;

        $draft = new OrderDraft(
            lines: $this->lines($items),
            customer: $customer,
            contactName: (string) $data['name'],
            contactPhone: $phone,
            contactEmail: $email ?? $customer?->email,
            shippingAddress: $shipping,
            billingAddress: null,
            districtId: $districtId,
            paymentMethod: PaymentMethod::from((string) $data['payment_method']),
            source: OrderSource::Staff,
            couponCode: $couponCode,
            note: is_string($data['note'] ?? null) && trim($data['note']) !== '' ? $data['note'] : null,
            idempotencyKey: $idempotencyKey,
            placedBy: $actor,
            historyNote: "Order placed by {$actor->name} from the admin panel",
            shippingCharge: $shippingCharge,
        );

        // Before anything is written, so a refusal stays in the activity log.
        $this->guard->checkBlocked($draft);

        $replay = $idempotencyKey !== null && Order::query()->where('idempotency_key', $idempotencyKey)->exists();

        if ($payment === PaymentStatus::PartiallyPaid && ! $replay) {
            $this->assertPartOfTotal($draft, $amount);
        }

        $order = $this->orders->place($draft);

        if ($replay) {
            // A retried click: the order and its payment were recorded the
            // first time.
            return $order;
        }

        return match ($payment) {
            PaymentStatus::Paid => $this->statuses->markPaid($order, $actor, 'Paid before the order was placed'),
            PaymentStatus::PartiallyPaid => $this->statuses->markPartiallyPaid($order, (int) $amount, $actor, 'Part paid before the order was placed'),
            default => $order,
        };
    }

    /**
     * A partial payment must be something, and less than the whole - checked
     * against the total the order will come to before it is placed, so a
     * wrong amount never leaves an order behind.
     *
     * @throws ValidationException
     */
    protected function assertPartOfTotal(OrderDraft $draft, ?int $amount): void
    {
        $total = $this->quotes->build(
            $draft->lines,
            $draft->customer,
            $draft->couponCode,
            $draft->districtId,
            $draft->contactPhone,
            strictCoupon: true,
            shippingOverride: $draft->shippingCharge,
        )['grand_total'];

        if ($amount === null || $amount < 1 || $amount >= $total) {
            throw ValidationException::withMessages([
                'amount' => 'A partial payment must be less than the order total ('.number_format($total / 100, 2).' taka). If all of it has been paid, choose Paid in full.',
            ]);
        }
    }

    /**
     * Shoppers only, read straight off the role pivot for the reason given on
     * {@see User::permissionGuard()}.
     *
     * @return Builder<User>
     */
    protected function customers(): Builder
    {
        $pivot = (string) config('permission.table_names.model_has_roles');
        $roles = (string) config('permission.table_names.roles');

        return User::query()->whereIn('users.id', DB::table($pivot)
            ->join($roles, "{$roles}.id", '=', "{$pivot}.role_id")
            ->where("{$roles}.name", RoleName::Customer->value)
            ->where("{$pivot}.model_type", (new User)->getMorphClass())
            ->select("{$pivot}.model_id"));
    }
}
