<?php

namespace App\Http\Controllers\Api\V1\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Shop\StoreAddressRequest;
use App\Http\Requests\Api\V1\Shop\UpdateAddressRequest;
use App\Http\Resources\Api\V1\Shop\AddressResource;
use App\Models\Address;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The customer's own address book. Orders keep their own copy of the address
 * they were sent to, so editing one here never changes a past order.
 */
class AddressController extends Controller
{
    /**
     * The customer's saved addresses, default first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $addresses = $this->owner($request)->addresses()
            ->with(['division:id,name,name_bn', 'district:id,name,name_bn'])
            ->orderByDesc('is_default_shipping')
            ->orderBy('id')
            ->get();

        return AddressResource::collection($addresses);
    }

    /**
     * Save a new address. The first one saved becomes the default.
     */
    public function store(StoreAddressRequest $request): JsonResponse
    {
        $user = $this->owner($request);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $address = DB::transaction(function () use ($user, $data): Address {
            $first = ! $user->addresses()->exists();

            $address = $user->addresses()->create($data);

            if ($first || ($data['is_default_shipping'] ?? false) || ($data['is_default_billing'] ?? false)) {
                $this->makeDefault($user, $address, (bool) ($data['is_default_shipping'] ?? $first), (bool) ($data['is_default_billing'] ?? $first));
            }

            return $address;
        });

        return AddressResource::make($address->load(['division', 'district']))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Change an address.
     */
    public function update(UpdateAddressRequest $request, int $address): AddressResource
    {
        $user = $this->owner($request);
        $model = $this->find($user, $address);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        DB::transaction(function () use ($user, $model, $data): void {
            $model->update($data);

            if (($data['is_default_shipping'] ?? false) || ($data['is_default_billing'] ?? false)) {
                $this->makeDefault($user, $model, (bool) ($data['is_default_shipping'] ?? false), (bool) ($data['is_default_billing'] ?? false));
            }
        });

        return new AddressResource($model->refresh()->load(['division', 'district']));
    }

    /**
     * Delete an address.
     */
    public function destroy(Request $request, int $address): JsonResponse
    {
        $this->find($this->owner($request), $address)->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * One default of each kind: setting a new one clears the old.
     */
    protected function makeDefault(User $user, Address $address, bool $shipping, bool $billing): void
    {
        if ($shipping) {
            $user->addresses()->whereKeyNot($address->id)->update(['is_default_shipping' => false]);
        }

        if ($billing) {
            $user->addresses()->whereKeyNot($address->id)->update(['is_default_billing' => false]);
        }

        $address->forceFill(array_filter([
            'is_default_shipping' => $shipping ?: null,
            'is_default_billing' => $billing ?: null,
        ]))->save();
    }

    protected function owner(Request $request): User
    {
        return $this->authenticatedUser($request);
    }

    protected function find(User $user, int $id): Address
    {
        return $user->addresses()->whereKey($id)->first() ?? throw new NotFoundHttpException;
    }
}
