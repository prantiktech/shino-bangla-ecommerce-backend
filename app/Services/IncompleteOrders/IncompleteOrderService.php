<?php

namespace App\Services\IncompleteOrders;

use App\Enums\ActivityLogName;
use App\Enums\IncompleteOrderStatus;
use App\Enums\OrderSource;
use App\Models\IncompleteOrder;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Pricing\PricingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Carts and Buy Now forms that never became an order.
 *
 * Each customer has at most one open record per source, so the frontend can
 * report every change - another item, a quantity, the next field typed - and
 * staff still see one customer to call. Placing the order closes it.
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
     * Staff record where they have got to: called or not, and what was said.
     */
    public function update(IncompleteOrder $record, User $actor, ?IncompleteOrderStatus $status, ?string $note, bool $noteGiven): IncompleteOrder
    {
        $before = ['status' => $record->status->value, 'admin_note' => $record->admin_note];

        if ($status !== null) {
            $record->status = $status;
        }

        if ($noteGiven) {
            $record->admin_note = $note;
        }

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
            changes: $this->audit->diff($before, ['status' => $record->status->value, 'admin_note' => $record->admin_note]),
            causer: $actor,
        );

        return $record;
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
                'variant_label' => $variant->optionValues->first()?->label(),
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
