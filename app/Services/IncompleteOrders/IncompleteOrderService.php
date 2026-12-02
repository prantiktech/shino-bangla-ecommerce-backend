<?php

namespace App\Services\IncompleteOrders;

use App\Enums\ActivityLogName;
use App\Enums\IncompleteOrderStatus;
use App\Enums\OrderSource;
use App\Enums\PaymentMethod;
use App\Exceptions\EmptyCartException;
use App\Exceptions\IncompleteOrderConvertedException;
use App\Exceptions\VariantUnavailableException;
use App\Models\IncompleteOrder;
use App\Models\IncompleteOrderItem;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Cart\CartService;
use App\Services\Checkout\DraftBuilder;
use App\Services\Checkout\OrderDraft;
use App\Services\Checkout\PlaceOrder;
use App\Services\Fraud\OrderGuard;
use App\Services\Pricing\PricingService;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Carts and Buy Now forms that never became an order.
 *
 * Each customer has at most one open record per source, so the frontend can
 * report every change - another item, a quantity, the next field typed - and
 * staff still see one customer to call. Placing the order closes it - the
 * customer doing so, or staff completing it for them after a call.
 */
class IncompleteOrderService
{
    /**
     * The detail fields a customer can type, as the table names them.
     */
    public const array DETAILS = [
        'name', 'phone', 'email', 'address_line1', 'address_line2', 'area', 'district_id', 'postcode', 'note',
    ];

    public function __construct(
        protected PricingService $pricing,
        protected AuditLogger $audit,
        protected CartService $carts,
        protected DraftBuilder $drafts,
        protected OrderGuard $guard,
        protected PlaceOrder $orders,
    ) {}

    /**
     * Record what the customer has now. The products sent replace the ones
     * kept before; a detail left out keeps whatever was typed before, so the
     * form can be reported field by field.
     *
     * @param  array<string, mixed>  $details  keyed as {@see self::DETAILS}
     * @param  list<array{variant_id: int, quantity: int}>  $items
     */
    public function record(OrderSource $source, ?User $customer, array $details, array $items): IncompleteOrder
    {
        $phone = isset($details['phone']) && is_string($details['phone']) ? $details['phone'] : null;
        $key = IncompleteOrder::openKey($source, $customer, $phone);
        $lines = $this->lines($customer, $items);

        try {
            return $this->write($key, $source, $customer, $details, $lines);
        } catch (UniqueConstraintViolationException) {
            // Two reports arrived together and both found nothing to update;
            // the other one has created the record, so this one updates it.
            return $this->write($key, $source, $customer, $details, $lines);
        }
    }

    /**
     * The customer emptied their cart: there is nothing left to call about.
     *
     * @return bool whether there was a record to remove
     */
    public function forget(OrderSource $source, ?User $customer, ?string $phone): bool
    {
        $record = IncompleteOrder::query()->where('open_key', IncompleteOrder::openKey($source, $customer, $phone))->first();

        if ($record === null) {
            return false;
        }

        DB::transaction(static function () use ($record): void {
            // Freed first, so the customer's next item starts a new record.
            $record->forceFill(['open_key' => null])->save();
            $record->delete();
        });

        return true;
    }

    /**
     * An order was placed: whatever the customer left unfinished from the same
     * place - their account, or the mobile number on the order - is now a sale.
     */
    public function convert(Order $order): void
    {
        IncompleteOrder::query()
            ->whereNotNull('open_key')
            ->where('source', $order->source)
            ->where(static function (Builder $query) use ($order): void {
                if ($order->user_id !== null) {
                    $query->where('user_id', $order->user_id);
                }

                $query->orWhere('phone', $order->contact_phone);
            })
            ->get()
            ->each(static fn (IncompleteOrder $record): bool => $record->forceFill([
                'status' => IncompleteOrderStatus::Converted,
                'open_key' => null,
                'order_id' => $order->id,
                'converted_at' => now(),
            ])->save());
    }

    /**
     * Staff record where they have got to - called or not, and what was said
     * - and put right the customer's details after speaking to them.
     *
     * The record keeps its `open_key`, so the customer's browser still finds
     * it; if they go on typing, what they type wins, as it is newer.
     *
     * @param  array<string, mixed>  $details  keyed as {@see self::DETAILS}; only those given change
     */
    public function update(IncompleteOrder $record, User $actor, ?IncompleteOrderStatus $status, ?string $note, bool $noteGiven, array $details = []): IncompleteOrder
    {
        $details = array_intersect_key($details, array_flip(self::DETAILS));
        $tracked = ['status', 'admin_note', ...array_keys($details)];
        $before = $this->auditable($record, $tracked);

        if ($status !== null) {
            $record->status = $status;
        }

        if ($noteGiven) {
            $record->admin_note = $note;
        }

        $record->forceFill($details);

        if (! $record->isDirty()) {
            return $record;
        }

        if ($record->isDirty('status') && $record->status === IncompleteOrderStatus::Contacted) {
            $record->forceFill(['contacted_by' => $actor->id, 'contacted_at' => now()]);
        }

        $record->save();

        $this->audit->record(
            ActivityLogName::Admin,
            'incomplete_order_updated',
            "Incomplete order #{$record->id} (".($record->phone ?? $record->user->phone ?? $record->name ?? 'customer').')',
            subject: $record,
            changes: $this->audit->diff($before, $this->auditable($record, $tracked)),
            causer: $actor,
        );

        return $record;
    }

    /**
     * Staff have called the customer and agreed the order: place it for them,
     * as a normal order would be - today's prices, the delivery charge for
     * their district, stock held, the customer told - paid cash on delivery.
     *
     * Only a blocked number is refused; the repeat-order, delivery-history
     * and phone-code checks are for orders nobody has spoken to.
     *
     * @throws ValidationException when a detail the order needs is missing
     * @throws VariantUnavailableException|EmptyCartException|IncompleteOrderConvertedException
     */
    public function complete(IncompleteOrder $record, User $actor): Order
    {
        if ($record->status === IncompleteOrderStatus::Converted) {
            throw new IncompleteOrderConvertedException;
        }

        $draft = $this->draft($record, $actor);

        // Before the transaction, so the refusal stays in the activity log.
        $this->guard->checkBlocked($draft);

        return DB::transaction(function () use ($record, $actor, $draft): Order {
            // Locked and read again: a second click, a colleague, or the
            // customer ordering may have got there in the meantime.
            $locked = IncompleteOrder::query()->whereKey($record->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === IncompleteOrderStatus::Converted) {
                throw new IncompleteOrderConvertedException;
            }

            $order = $this->orders->place($draft);

            $locked->forceFill([
                'status' => IncompleteOrderStatus::Converted,
                'open_key' => null,
                'order_id' => $order->id,
                'converted_at' => now(),
                'contacted_by' => $actor->id,
                'contacted_at' => $locked->contacted_at ?? now(),
            ])->save();

            $this->audit->record(
                ActivityLogName::Admin,
                'incomplete_order_completed',
                "Incomplete order #{$locked->id} completed as order {$order->number}",
                subject: $locked,
                properties: ['order_id' => $order->id, 'order_number' => $order->number],
                causer: $actor,
            );

            return $order;
        });
    }

    /**
     * The order the record describes. The customer's account, when they were
     * signed in and it still exists, fills in what they did not type and sets
     * their prices.
     *
     * @throws ValidationException|VariantUnavailableException|EmptyCartException
     */
    protected function draft(IncompleteOrder $record, User $actor): OrderDraft
    {
        $record->loadMissing(['items', 'user']);
        $customer = $record->user !== null && ! $record->user->trashed() ? $record->user : null;

        $name = $this->filled($record->name) ?? $this->filled($customer?->name);
        $phone = $this->filled($record->phone) ?? $this->filled($customer?->phone);
        $email = $this->filled($record->email) ?? $this->filled($customer?->email);

        $line1 = $this->filled($record->address_line1);

        if ($name === null || $phone === null || $line1 === null || $record->district_id === null) {
            throw ValidationException::withMessages(array_filter([
                'name' => $name === null ? 'Add the customer\'s name before completing the order.' : null,
                'phone' => $phone === null ? 'Add the customer\'s mobile number before completing the order.' : null,
                'address.line1' => $line1 === null ? 'Add the delivery address before completing the order.' : null,
                'address.district_id' => $record->district_id === null ? 'Choose the district, which sets the delivery charge.' : null,
            ]));
        }

        $shipping = $this->drafts->snapshot([
            'name' => $name,
            'phone' => $phone,
            'line1' => $line1,
            'line2' => $record->address_line2,
            'area' => $record->area,
            'district_id' => $record->district_id,
            'postcode' => $record->postcode,
        ]);

        return new OrderDraft(
            lines: $this->orderLines($record),
            customer: $customer,
            contactName: $name,
            contactPhone: $phone,
            contactEmail: $email,
            shippingAddress: $shipping,
            billingAddress: null,
            districtId: $record->district_id,
            paymentMethod: PaymentMethod::CashOnDelivery,
            source: $record->source,
            note: $this->filled($record->note),
            placedBy: $actor,
            historyNote: "Order placed by {$actor->name} from incomplete order #{$record->id}",
        );
    }

    /**
     * The products as the customer left them, checked the way the cart checks
     * them: still on sale, in stock, within the quantities allowed.
     *
     * @return list<array{variant: ProductVariant, quantity: int}>
     *
     * @throws VariantUnavailableException|EmptyCartException
     */
    protected function orderLines(IncompleteOrder $record): array
    {
        if ($record->items->isEmpty()) {
            throw new EmptyCartException;
        }

        $onSale = $this->carts->visibleVariantIds(array_values(array_filter(
            $record->items->pluck('product_variant_id')->all(),
            static fn ($id): bool => $id !== null,
        )));

        $variants = ProductVariant::query()
            ->whereKey($onSale)
            ->with(['product' => static fn ($query) => $query->with('mainImage'), 'optionValues'])
            ->get()
            ->keyBy('id');

        return array_values($record->items->map(function (IncompleteOrderItem $item) use ($variants): array {
            $variant = $item->product_variant_id === null ? null : $variants->get($item->product_variant_id);

            if (! $variant instanceof ProductVariant) {
                throw new VariantUnavailableException("\"{$item->product_name}\" is no longer on sale, so this order cannot be completed.");
            }

            $this->carts->assertBuyable($variant, $item->quantity);

            return ['variant' => $variant, 'quantity' => $item->quantity];
        })->all());
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    protected function auditable(IncompleteOrder $record, array $fields): array
    {
        $values = [];

        foreach ($fields as $field) {
            $value = $record->getAttribute($field);
            $values[$field] = $value instanceof BackedEnum ? $value->value : $value;
        }

        return $values;
    }

    protected function filled(?string $value): ?string
    {
        return $value === null || trim($value) === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  list<array<string, mixed>>  $lines
     */
    protected function write(string $key, OrderSource $source, ?User $customer, array $details, array $lines): IncompleteOrder
    {
        return DB::transaction(static function () use ($key, $source, $customer, $details, $lines): IncompleteOrder {
            $record = IncompleteOrder::query()->where('open_key', $key)->lockForUpdate()->first() ?? new IncompleteOrder;

            $record->forceFill([
                'source' => $source,
                'open_key' => $key,
                'user_id' => $customer?->id,
                ...array_intersect_key($details, array_flip(self::DETAILS)),
                'last_activity_at' => now(),
            ])->save();

            $record->items()->delete();
            $record->items()->createMany($lines);

            return $record;
        });
    }

    /**
     * Each product as the customer saw it: its name, variant and the price
     * they would have paid.
     *
     * @param  list<array{variant_id: int, quantity: int}>  $items
     * @return list<array<string, mixed>>
     */
    protected function lines(?User $customer, array $items): array
    {
        $variants = ProductVariant::query()
            ->whereKey(array_column($items, 'variant_id'))
            ->with(['product' => static fn ($query) => $query->withTrashed()->with('mainImage'), 'optionValues'])
            ->get()
            ->keyBy('id');

        $prices = $this->pricing->quoteMany($customer, $variants);
        $lines = [];

        foreach ($items as $item) {
            $variant = $variants->get($item['variant_id']);

            if (! $variant instanceof ProductVariant) {
                continue;
            }

            $unitPrice = $prices[$variant->id]->unitPrice;

            $lines[] = [
                'product_id' => $variant->product_id,
                'product_variant_id' => $variant->id,
                'product_name' => $variant->product->name ?? $variant->sku,
                'variant_label' => $variant->optionLabel(),
                'sku' => $variant->sku,
                'image_url' => $variant->product?->mainImage?->url,
                'quantity' => $item['quantity'],
                'unit_price' => $unitPrice,
                'line_total' => $unitPrice * $item['quantity'],
            ];
        }

        return $lines;
    }
}
