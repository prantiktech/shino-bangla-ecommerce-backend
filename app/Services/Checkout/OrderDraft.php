<?php

namespace App\Services\Checkout;

use App\Enums\OrderSource;
use App\Enums\PaymentMethod;
use App\Models\Cart;
use App\Models\ProductVariant;
use App\Models\User;

/**
 * Everything needed to place an order, gathered from the cart or from Buy Now
 * before anything is written.
 */
final readonly class OrderDraft
{
    /**
     * @param  list<array{variant: ProductVariant, quantity: int}>  $lines
     * @param  array<string, mixed>  $shippingAddress  a copy, not a reference to the address book
     * @param  array<string, mixed>|null  $billingAddress  null means "same as delivery"
     */
    public function __construct(
        public array $lines,
        public ?User $customer,
        public string $contactName,
        public string $contactPhone,
        public ?string $contactEmail,
        public array $shippingAddress,
        public ?array $billingAddress,
        public ?int $districtId,
        public PaymentMethod $paymentMethod,
        public OrderSource $source,
        public ?string $couponCode = null,
        public ?string $note = null,
        public ?string $idempotencyKey = null,
        public ?Cart $cart = null,
        public ?string $ipHash = null,
        public ?string $ipAddress = null,
        public ?string $customerIp = null,
        // Set when staff place the order for the customer: the first history
        // line then names them and says where it came from.
        public ?User $placedBy = null,
        public ?string $historyNote = null,
        // A delivery charge staff agreed with the customer, in place of the
        // zone's rate (0 = free delivery); null charges the zone's rate.
        public ?int $shippingCharge = null,
    ) {}
}
