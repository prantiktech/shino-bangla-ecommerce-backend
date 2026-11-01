<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreExpenseCategoryRequest;
use App\Http\Requests\Api\V1\Admin\UpdateExpenseCategoryRequest;
use App\Http\Resources\Api\V1\Admin\ExpenseCategoryResource;
use App\Models\ExpenseCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * The owner's list of what money goes on. Reading needs `accounting.view`;
 * adding, renaming and deleting need `accounting.create`, `.update` and
 * `.delete`.
 *
 * Deleting a category takes it off this list and out of the choices for new
 * expenses. Expenses already entered under it keep it, and keep counting.
 */
class ExpenseCategoryController extends Controller
{
    /**
     * Alphabetical, with how many expenses each holds and what they add up to.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $categories = ExpenseCategory::query()
            ->withCount('expenses')
            ->withSum('expenses', 'amount')
            ->when($request->filled('q'), fn ($query) => $query->where('name', 'like', '%'.addcslashes($request->string('q')->toString(), '%_\\').'%'))
            ->orderBy('name')
            ->paginate($this->perPage($request));

        return ExpenseCategoryResource::collection($categories);
    }

    public function store(StoreExpenseCategoryRequest $request): JsonResponse
    {
        $category = ExpenseCategory::query()->create($request->validated());

        return ExpenseCategoryResource::make($category->loadCount('expenses')->loadSum('expenses', 'amount'))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateExpenseCategoryRequest $request, ExpenseCategory $expenseCategory): ExpenseCategoryResource
    {
        $expenseCategory->fill($request->validated())->save();

        return new ExpenseCategoryResource($expenseCategory->loadCount('expenses')->loadSum('expenses', 'amount'));
    }

    public function destroy(ExpenseCategory $expenseCategory): JsonResponse
    {
        $expenseCategory->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
