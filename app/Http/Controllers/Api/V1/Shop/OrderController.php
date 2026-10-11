<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Enums\OrderStatus;
use App\Exceptions\OrderNotCancellableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Shop\CancelOrderRequest;
use App\Http\Requests\Api\V1\Shop\TrackOrderRequest;
use App\Http\Resources\Api\V1\Shop\OrderResource;
use App\Http\Resources\Api\V1\Shop\OrderSummaryResource;
use App\Models\Order;
use App\Services\Auth\IdentifierNormalizer;
use App\Services\Orders\InvoiceRenderer;
use App\Services\Orders\OrderStatusService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The customer's own orders, and the public tracking lookup.
 *
 * Orders are addressed by their number - `260920-K4M2P` - not by a row id,
 * which nobody can read out over the phone and anyone could guess.
 */
class OrderController extends Controller
{
    public function __construct(
        protected OrderStatusService $statuses,
        protected InvoiceRenderer $invoices,
    ) {}

    /**
     * The customer's orders, newest first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $orders = Order::query()
            ->forCustomer($this->authenticatedUser($request))
            ->with('items:id,order_id,product_name,variant_label,image_url,quantity')
            ->orderByDesc('placed_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return OrderSummaryResource::collection($orders);
    }

    /**
     * One order in full, with its timeline.
     */
    public function show(Request $request, string $number): OrderResource
    {
        return new OrderResource($this->own($request, $number)->load(['items', 'history', 'shipment']));
    }

    /**
     * Cancel an order the shop has not started packing. Anything later has to
     * be asked for: the stock is already committed and it may be on its way.
     *
     * @throws OrderNotCancellableException
     */
    public function cancel(CancelOrderRequest $request, string $number): OrderResource
    {
        $customer = $this->authenticatedUser($request);
        $order = $this->own($request, $number);

        if (! $order->status->isCustomerCancellable()) {
            throw new OrderNotCancellableException($order->status);
        }

        $this->statuses->transition(
            $order,
            OrderStatus::Cancelled,
            $customer,
            $request->filled('reason') ? $request->string('reason')->toString() : 'Cancelled by the customer',
        );

        return new OrderResource($order->refresh()->load(['items', 'history', 'shipment']));
    }

    /**
     * The order's invoice, as a PDF.
     */
    public function invoice(Request $request, string $number): Response
    {
        return $this->pdf($this->own($request, $number));
    }

    /**
     * Track an order without signing in: its number and the mobile number it
     * was placed with. A wrong pair answers exactly as an unknown order does,
     * so the endpoint cannot be used to find out which numbers shop here.
     */
    public function track(TrackOrderRequest $request): OrderResource
    {
        $phone = app(IdentifierNormalizer::class)->normalize($request->string('phone')->toString());

        $order = $phone === null || $phone->isEmail() ? null : Order::query()
            ->where('number', $request->string('number')->toString())
            ->where('contact_phone', $phone->value)
            ->with(['items', 'history', 'shipment'])
            ->first();

        return new OrderResource($order ?? throw new NotFoundHttpException('No order was found with that number and mobile number.'));
    }

    protected function pdf(Order $order): Response
    {
        return new Response($this->invoices->render($order), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->invoices->filename($order).'"',
        ]);
    }

    /**
     * An order belonging to the signed-in customer, or a 404. A guest order is
     * theirs once the number it was placed with has been verified on their
     * account, which is what attached it to them.
     */
    protected function own(Request $request, string $number): Order
    {
        $customer = $this->authenticatedUser($request);

        return Order::query()
            ->where('number', $number)
            ->forCustomer($customer)
            ->first() ?? throw new NotFoundHttpException;
    }
}
