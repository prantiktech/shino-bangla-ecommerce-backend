<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreCouponRequest;
use App\Http\Requests\Api\V1\Admin\UpdateCouponRequest;
use App\Http\Resources\Api\V1\Admin\CouponResource;
use App\Models\Coupon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Discount codes.
 */
class CouponController extends Controller
{
    /**
     * Coupons, newest first. Requires `discounts.view`. `q` searches the
     * code; `status` is `active`, `scheduled`, `expired` or `used_up`.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $now = now();

        $coupons = Coupon::query()
            ->withCount('redemptions')
            ->when($request->filled('q'), fn ($query) => $query->where('code', 'like', '%'.$request->string('q')->toString().'%'))
            ->when($request->string('status')->toString() === 'active', fn ($query) => $query
                ->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', $now)))
            ->when($request->string('status')->toString() === 'scheduled', fn ($query) => $query->where('starts_at', '>', $now))
            ->when($request->string('status')->toString() === 'expired', fn ($query) => $query->where('expires_at', '<', $now))
            ->when($request->string('status')->toString() === 'used_up', fn ($query) => $query->whereNotNull('usage_limit')->whereColumn('used_count', '>=', 'usage_limit'))
            ->latest('id')
            ->paginate($this->perPage($request));

        return CouponResource::collection($coupons);
    }

    /**
     * One coupon, with how often it has been used. Requires `discounts.view`.
     */
    public function show(Coupon $coupon): CouponResource
    {
        return new CouponResource($coupon->loadCount('redemptions'));
    }

    /**
     * Create a coupon. Requires `discounts.create`.
     */
    public function store(StoreCouponRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $coupon = Coupon::query()->create($data);

        return CouponResource::make($coupon)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Edit a coupon. Requires `discounts.update`. Past uses are unaffected.
     */
    public function update(UpdateCouponRequest $request, Coupon $coupon): CouponResource
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $coupon->update($data);

        return new CouponResource($coupon->refresh()->loadCount('redemptions'));
    }

    /**
     * Delete a coupon. Requires `discounts.delete`. Orders that used it keep
     * their record of it.
     */
    public function destroy(Coupon $coupon): JsonResponse
    {
        $coupon->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
