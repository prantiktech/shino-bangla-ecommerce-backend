<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\IncompleteOrderStatus;
use App\Enums\OrderSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\UpdateIncompleteOrderRequest;
use App\Http\Resources\Api\V1\Admin\IncompleteOrderResource;
use App\Models\IncompleteOrder;
use App\Models\User;
use App\Services\IncompleteOrders\IncompleteOrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Carts and Buy Now forms customers filled in but never ordered, for staff to
 * ring and make the sale. Reading needs `incomplete-orders.view`; marking one
 * as called, writing a note, correcting the customer's details or completing
 * it as an order, `incomplete-orders.update`.
 */
class IncompleteOrderController extends Controller
{
    public function __construct(protected IncompleteOrderService $service) {}

    /**
     * Most recently active first. Filters: `status` (`open`, `contacted`,
     * `converted`), `source` (`cart`, `buy_now`), `logged_in` (true or false),
     * `from` and `to` on the last activity, and `q` on the name, mobile number
     * or email - typed or on the account.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = IncompleteOrder::query()->with($this->relations());

        $status = IncompleteOrderStatus::tryFrom($request->string('status')->toString());

        if ($status !== null) {
            $query->where('status', $status);
        }

        $source = OrderSource::tryFrom($request->string('source')->toString());

        if ($source !== null) {
            $query->where('source', $source);
        }

        if ($request->has('logged_in')) {
            $request->boolean('logged_in') ? $query->whereNotNull('user_id') : $query->whereNull('user_id');
        }

        if ($request->filled('from')) {
            $query->where('last_activity_at', '>=', $request->date('from')?->startOfDay());
        }

        if ($request->filled('to')) {
            $query->where('last_activity_at', '<=', $request->date('to')?->endOfDay());
        }

        if ($request->filled('q')) {
            $term = '%'.addcslashes($request->string('q')->toString(), '%_\\').'%';

            $query->where(static fn (Builder $query) => $query
                ->where('name', 'like', $term)
                ->orWhere('phone', 'like', $term)
                ->orWhere('email', 'like', $term)
                ->orWhereIn('user_id', User::withTrashed()
                    ->select('id')
                    ->where(static fn (Builder $user) => $user
                        ->where('name', 'like', $term)
                        ->orWhere('phone', 'like', $term)
                        ->orWhere('email', 'like', $term))));
        }

        $records = $query->orderByDesc('last_activity_at')->orderByDesc('id')->paginate($this->perPage($request));

        return IncompleteOrderResource::collection($records)->additional(['meta' => [
            'statuses' => $this->statusCounts(),
        ]]);
    }

    /**
     * One record.
     */
    public function show(IncompleteOrder $incompleteOrder): IncompleteOrderResource
    {
        return new IncompleteOrderResource($incompleteOrder->load($this->relations()));
    }

    /**
     * Mark it `contacted` (or back to `open`), write a note, correct the
     * customer's `name`, `phone`, `email`, `address` or `note` - any of them.
     * An empty note clears it. A converted one keeps its status and details.
     */
    public function update(UpdateIncompleteOrderRequest $request, IncompleteOrder $incompleteOrder): IncompleteOrderResource
    {
        $this->service->update(
            $incompleteOrder,
            $this->authenticatedUser($request),
            IncompleteOrderStatus::tryFrom($request->string('status')->toString()),
            $request->filled('admin_note') ? $request->string('admin_note')->toString() : null,
            $request->has('admin_note'),
            $request->details(),
        );

        return new IncompleteOrderResource($incompleteOrder->refresh()->load($this->relations()));
    }

    /**
     * Place the order for the customer after speaking to them: cash on
     * delivery, today's prices, the delivery charge for their district. It
     * then appears in the order list as Pending, like any other order.
     *
     * Needs a name, mobile number, address and district on the record. A
     * blocked number is refused (`CUSTOMER_BLOCKED`), a product gone off sale
     * too (`VARIANT_UNAVAILABLE`), and completing one that is already an order
     * gives `INCOMPLETE_ORDER_CONVERTED`.
     */
    public function complete(Request $request, IncompleteOrder $incompleteOrder): JsonResponse
    {
        $this->service->complete($incompleteOrder, $this->authenticatedUser($request));

        return (new IncompleteOrderResource($incompleteOrder->refresh()->load($this->relations())))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * @return array<int|string, mixed>
     */
    protected function relations(): array
    {
        return ['items', 'user', 'district:id,name', 'contactedBy:id,name', 'order:id,number'];
    }

    /**
     * How many there are of each status, for the tabs above the list.
     *
     * @return array<string, int>
     */
    protected function statusCounts(): array
    {
        $counts = IncompleteOrder::query()
            ->toBase()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $result = [];

        foreach (IncompleteOrderStatus::cases() as $status) {
            $result[$status->value] = (int) ($counts[$status->value] ?? 0);
        }

        return $result;
    }
}
