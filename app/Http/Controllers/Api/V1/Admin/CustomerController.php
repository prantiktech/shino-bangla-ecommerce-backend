<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\OrderStatus;
use App\Enums\RoleName;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\UpdateCustomerRequest;
use App\Http\Resources\Api\V1\Admin\CustomerResource;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The shop's customers. Requires `customers.view`; changing or deactivating
 * one needs `customers.update`, deleting `customers.delete`.
 *
 * Only shoppers appear here - staff accounts are managed under `/staff`, and
 * mixing the two would let somebody with `customers.update` quietly edit a
 * colleague.
 */
class CustomerController extends Controller
{
    /**
     * Customers, with what they have spent. `q` searches name, email and
     * mobile number; `is_active`, `has_orders` and `sort` (`spent`, `orders`,
     * `newest`) narrow it further.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = $this->customers();

        if ($request->filled('q')) {
            $term = '%'.addcslashes($request->string('q')->toString(), '%_\\').'%';

            $query->where(static fn (Builder $query) => $query
                ->where('name', 'like', $term)
                ->orWhere('email', 'like', $term)
                ->orWhere('phone', 'like', $term));
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        // The spend is joined once for the whole page rather than asked per
        // row, which is what keeps this screen usable with many customers.
        $query->leftJoinSub(
            Order::query()
                ->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::Returned, OrderStatus::Refunded])
                ->whereNotNull('user_id')
                ->toBase()
                ->selectRaw('user_id, count(*) as orders_count, coalesce(sum(grand_total), 0) as spent, max(placed_at) as last_order_at')
                ->groupBy('user_id'),
            'order_stats',
            'order_stats.user_id',
            '=',
            'users.id',
        )->select([
            'users.*',
            DB::raw('coalesce(order_stats.orders_count, 0) as orders_count'),
            DB::raw('coalesce(order_stats.spent, 0) as spent'),
            DB::raw('order_stats.last_order_at as last_order_at'),
        ]);

        if ($request->boolean('has_orders')) {
            $query->whereNotNull('order_stats.user_id');
        }

        match ($request->string('sort')->toString()) {
            'spent' => $query->orderByDesc('spent'),
            'orders' => $query->orderByDesc('orders_count'),
            default => $query->orderByDesc('users.id'),
        };

        return CustomerResource::collection($query->paginate($this->perPage($request)));
    }

    /**
     * One customer, with their recent orders and addresses.
     */
    public function show(Request $request, int $customer): CustomerResource
    {
        $user = $this->find($customer);

        $user->setAttribute('orders_count', Order::query()->forCustomer($user)->count());
        $user->setAttribute('spent', (int) Order::query()
            ->forCustomer($user)
            ->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::Returned, OrderStatus::Refunded])
            ->sum('grand_total'));

        return new CustomerResource($user->load([
            'addresses.district:id,name',
            'customerGroup:id,name',
        ]));
    }

    /**
     * Change what the shop may change: the name, and whether the account is
     * active. Not the password, not the email address, not the mobile number -
     * those are the customer's own, and changing one would be a way of taking
     * an account over.
     */
    public function update(UpdateCustomerRequest $request, int $customer): CustomerResource
    {
        $user = $this->find($customer);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $user->forceFill(array_intersect_key($data, array_flip(['name', 'is_active'])))->save();

        if (array_key_exists('is_active', $data) && $data['is_active'] === false) {
            // A deactivated account must not keep working until its tokens
            // happen to expire.
            $user->tokens()->delete();
        }

        return new CustomerResource($user->refresh()->load(['addresses.district:id,name', 'customerGroup:id,name']));
    }

    /**
     * Delete a customer. Their orders stay - they are the shop's records as
     * much as the customer's - but stop naming an account.
     */
    public function destroy(int $customer): JsonResponse
    {
        $user = $this->find($customer);

        $user->tokens()->delete();
        $user->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @return Builder<User>
     */
    protected function customers(): Builder
    {
        $pivot = (string) config('permission.table_names.model_has_roles');
        $roles = (string) config('permission.table_names.roles');

        // Read straight off the pivot rather than through Spatie's relations,
        // for the reason given on User::permissionGuard().
        return User::query()->whereIn('users.id', DB::table($pivot)
            ->join($roles, "{$roles}.id", '=', "{$pivot}.role_id")
            ->where("{$roles}.name", RoleName::Customer->value)
            ->where("{$pivot}.model_type", (new User)->getMorphClass())
            ->select("{$pivot}.model_id"));
    }

    protected function find(int $id): User
    {
        return $this->customers()->whereKey($id)->first() ?? throw new NotFoundHttpException;
    }
}
