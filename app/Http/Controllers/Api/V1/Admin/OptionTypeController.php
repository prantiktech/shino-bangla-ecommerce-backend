<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Exceptions\OptionTypeInUseException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreOptionTypeRequest;
use App\Http\Requests\Api\V1\Admin\UpdateOptionTypeRequest;
use App\Http\Resources\Api\V1\Admin\OptionTypeResource;
use App\Models\OptionType;
use App\Models\Product;
use App\Models\ProductOption;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * The kinds of choice products offer: Size, Weight, Volume. Picked from when
 * setting up a product sold in several forms.
 */
class OptionTypeController extends Controller
{
    /**
     * Every option type. Requires `products.view`.
     */
    public function index(): AnonymousResourceCollection
    {
        return OptionTypeResource::collection(OptionType::query()->orderBy('name')->get());
    }

    /**
     * Create one. Requires `products.update`.
     */
    public function store(StoreOptionTypeRequest $request): JsonResponse
    {
        $optionType = OptionType::query()->create(['name' => $request->string('name')->trim()->toString()]);

        return OptionTypeResource::make($optionType)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Rename one. Requires `products.update`.
     */
    public function update(UpdateOptionTypeRequest $request, OptionType $optionType): OptionTypeResource
    {
        $optionType->update(['name' => $request->string('name')->trim()->toString()]);

        return new OptionTypeResource($optionType);
    }

    /**
     * Delete one no product uses. Requires `products.update`.
     */
    public function destroy(OptionType $optionType): JsonResponse
    {
        $inUse = ProductOption::query()
            ->where('option_type_id', $optionType->id)
            ->whereIn('product_id', Product::query()->select('id'))
            ->exists();

        if ($inUse) {
            throw new OptionTypeInUseException;
        }

        $optionType->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
