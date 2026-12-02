<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CourierName;
use App\Enums\OrderSource;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\BulkInvoiceRequest;
use App\Http\Requests\Api\V1\Admin\MarkOrderPaidRequest;
use App\Http\Requests\Api\V1\Admin\OrderSummaryRequest;
use App\Http\Requests\Api\V1\Admin\UpdateOrderAddressRequest;
use App\Http\Requests\Api\V1\Admin\UpdateOrderStatusRequest;
use App\Http\Resources\Api\V1\Admin\OrderListResource;
use App\Http\Resources\Api\V1\Admin\OrderResource;
use App\Http\Resources\Api\V1\Admin\OrderSummaryResource;
use App\Models\Order;
use App\Services\Analytics\OrderSummary;
use App\Services\Orders\BulkInvoiceRenderer;
use App\Services\Orders\InvoiceRenderer;
use App\Services\Orders\OrderAddressService;
use App\Services\Orders\OrderStatusService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Orders, as the shop works through them.
 *
 * Reading needs `orders.view`. Moving an order on needs whichever permission
 * that step calls for - packing is `orders.fulfil`, cancelling is
 * `orders.cancel`, refunding is `orders.refund` - so a packer cannot write off
 * an order and a bookkeeper cannot mark one shipped.
 */
class OrderController extends Controller
{
    public function __construct(
        protected OrderStatusService $statuses,
        protected InvoiceRenderer $invoices,
        protected OrderSummary $summary,
        protected BulkInvoiceRenderer $bulkInvoices,
        protected OrderAddressService $addresses,
    ) {}

    /**
     * The order list, newest first. Requires `orders.view`.
     *
     * Filters: `status`, `payment_status`, `payment_method`, `source`
     * (`staff` = placed from the admin panel), `placed_by` (the staff member
     * who placed it), `handled_by` (the staff member who last changed its
     * status or payment), `customer_id`, `zone_id` (delivery zone), `from` and `to` (dates),
     * `product` (a product name or SKU on the order), `courier` (the courier
     * it was sent with), and `q` - an order number, a mobile number or a
     * customer's name.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Order::query()->withCount('items')->with(['shipment', 'placedBy:id,name', 'handledBy:id,name']);

        if ($request->filled('q')) {
            $term = '%'.addcslashes($request->string('q')->toString(), '%_\\').'%';

            $query->where(static fn (Builder $query) => $query
                ->where('number', 'like', $term)
                ->orWhere('contact_phone', 'like', $term)
                ->orWhere('contact_name', 'like', $term));
        }

        $filters = [
            'status' => OrderStatus::tryFrom($request->string('status')->toString()),
            'payment_status' => PaymentStatus::tryFrom($request->string('payment_status')->toString()),
            'payment_method' => PaymentMethod::tryFrom($request->string('payment_method')->toString()),
            'source' => OrderSource::tryFrom($request->string('source')->toString()),
        ];

        foreach ($filters as $field => $value) {
            if ($value !== null) {
                $query->where($field, $value->value);
            }
        }

        if ($request->filled('product')) {
            $product = '%'.addcslashes($request->string('product')->toString(), '%_\\').'%';

            // Grouped, so the "or" stays inside this order's own items.
            $query->whereHas('items', static fn (Builder $items) => $items->where(
                static fn (Builder $match) => $match
                    ->where('order_items.product_name', 'like', $product)
                    ->orWhere('order_items.sku', 'like', $product),
            ));
        }

        $courier = CourierName::tryFrom($request->string('courier')->toString());

        if ($courier !== null) {
            $query->whereHas('shipment', static fn (Builder $shipment) => $shipment->where('shipments.courier', $courier->value));
        }

        if ($request->filled('customer_id')) {
            $query->where('user_id', $request->integer('customer_id'));
        }

        if ($request->filled('placed_by')) {
            $query->where('placed_by', $request->integer('placed_by'));
        }

        if ($request->filled('handled_by')) {
            $query->where('handled_by', $request->integer('handled_by'));
        }

        if ($request->filled('zone_id')) {
            $query->where('shipping_zone_id', $request->integer('zone_id'));
        }

        if ($request->filled('from')) {
            $query->where('placed_at', '>=', $request->date('from'));
        }

        if ($request->filled('to')) {
            $query->where('placed_at', '<=', $request->date('to'));
        }

        $query->orderByDesc('placed_at')->orderByDesc('id');

        return OrderListResource::collection($query->paginate($this->perPage($request)));
    }

    /**
     * Counts for the order screen over a period. Requires `orders.view`.
     *
     * `from` and `to` are dates (`YYYY-MM-DD`), both included; leave out
     * `from` for all time and `to` for up to today. Returns how many orders
     * were placed, how many sit at each step and each payment status, and the
     * period's sales: their count, total and average, in poisha. Sales leave
     * out cancelled, returned and refunded orders.
     */
    public function summary(OrderSummaryRequest $request): OrderSummaryResource
    {
        $from = $request->filled('from') ? Carbon::parse($request->string('from')->toString())->startOfDay() : null;
        $to = $request->filled('to') ? Carbon::parse($request->string('to')->toString())->endOfDay() : Carbon::now()->endOfDay();

        return new OrderSummaryResource($this->summary->build($from, $to));
    }

    /**
     * One order in full, with its lines and everything that has happened to
     * it. Requires `orders.view`.
     */
    public function show(Order $order): OrderResource
    {
        return new OrderResource($order->load(['items', 'history.user:id,name', 'payments', 'shipment.bookedBy:id,name']));
    }

    /**
     * Move the order on: confirm, pack, ship, deliver, cancel, return, refund.
     *
     * Only the steps allowed from where it is now are accepted; anything else
     * is refused with `INVALID_ORDER_TRANSITION` rather than being forced.
     * Cancelling or returning puts the stock back.
     */
    public function updateStatus(UpdateOrderStatusRequest $request, Order $order): OrderResource
    {
        $actor = $this->authenticatedUser($request);
        $status = OrderStatus::from($request->string('status')->toString());
        $needed = $status->permission();

        if (! $actor->can($needed->value)) {
            throw new AuthorizationException("Moving an order to {$status->value} needs the {$needed->value} permission.");
        }

        $this->statuses->transition(
            $order,
            $status,
            $actor,
            $request->filled('note') ? $request->string('note')->toString() : null,
        );

        return new OrderResource($order->refresh()->load(['items', 'history.user:id,name', 'payments', 'shipment.bookedBy:id,name']));
    }

    /**
     * Mark an order paid, partially paid or unpaid. Requires `orders.update`.
     *
     * `payment_status` is `paid` (the default), `partially_paid` or `unpaid`,
     * and any of them may be set at any time - a payment recorded by mistake
     * can be taken back. `partially_paid` needs `amount`: everything received
     * so far, in poisha, more than 0 and less than the total; send it again to
     * correct or top it up. The order's `amount_paid` and `amount_due` follow.
     *
     * Marking paid or partially paid an order that is still waiting also
     * confirms it; marking it unpaid again leaves its status alone. Every
     * change is in the activity log, with the note.
     */
    public function markPaid(MarkOrderPaidRequest $request, Order $order): OrderResource
    {
        $actor = $this->authenticatedUser($request);
        $note = $request->filled('note') ? $request->string('note')->toString() : null;
        $partialAmount = $request->partialAmount();

        if ($request->input('payment_status') === PaymentStatus::Unpaid->value) {
            $this->statuses->changePaymentStatus($order, PaymentStatus::Unpaid, $actor, $note);
        } elseif ($partialAmount !== null) {
            $this->statuses->markPartiallyPaid($order, $partialAmount, $actor, $note);
        } else {
            $this->statuses->markPaid($order, $actor, $note);
        }

        return new OrderResource($order->refresh()->load(['items', 'history.user:id,name', 'payments', 'shipment.bookedBy:id,name']));
    }

    /**
     * Change where the order goes, when the customer rings with a new address.
     * Requires `orders.update`, and works at any point in the order's life.
     *
     * The receiver's name, mobile number and address are replaced; the
     * customer's own contact details stay. When the new district is in
     * another delivery zone the delivery charge, its VAT and the total are
     * worked out again, unless `keep_delivery_charge` is sent or the charge
     * is locked - booked with a courier, shipped or finished with, or paid
     * for (`delivery.charge_locked`). Every change is in the activity log.
     */
    public function updateAddress(UpdateOrderAddressRequest $request, Order $order): OrderResource
    {
        $this->addresses->update(
            $order,
            $request->string('name')->toString(),
            $request->string('phone')->toString(),
            $request->address(),
            $request->boolean('keep_delivery_charge'),
            $this->authenticatedUser($request),
        );

        return new OrderResource($order->refresh()->load(['items', 'history.user:id,name', 'payments', 'shipment.bookedBy:id,name']));
    }

    /**
     * The order's invoice, as a PDF. Requires `orders.view`.
     */
    public function invoice(Order $order): Response
    {
        return new Response($this->invoices->render($order), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->invoices->filename($order).'"',
        ]);
    }

    /**
     * Several orders' invoices in one PDF, packed onto A4 pages and split by
     * dashed cutting lines, for printing a batch at once. Requires
     * `orders.view`.
     *
     * The body's `ids` is an array of up to 100 order ids; the invoices
     * follow the order of that array. An invoice is never split across pages:
     * one that does not fit in the space left starts the next page.
     */
    public function invoices(BulkInvoiceRequest $request): Response
    {
        $ids = $request->orderIds();
        $orders = Order::query()->with('items')->findMany($ids)
            ->sortBy(static fn (Order $order): int|false => array_search($order->id, $ids, true))
            ->values()
            ->all();

        return new Response($this->bulkInvoices->renderMany($orders), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->bulkInvoices->filenameFor(count($orders)).'"',
        ]);
    }
}
