<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreExpenseRequest;
use App\Http\Requests\Api\V1\Admin\UpdateExpenseRequest;
use App\Http\Resources\Api\V1\Admin\ExpenseResource;
use App\Models\Expense;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the shop spends that is not stock, taken off gross profit on the
 * accounting page. Reading needs `accounting.view`; entering, correcting and
 * deleting need `accounting.create`, `.update` and `.delete`. Every change is
 * in the activity log.
 */
class ExpenseController extends Controller
{
    /**
     * Newest first, by the day spent. Filters: `from` and `to` on that day,
     * `category_id`, and `q` on the description, reference and note.
     * `meta.total_amount` adds up everything the filters match, not only
     * this page.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Expense::query();

        if ($request->filled('from')) {
            $query->where('spent_on', '>=', Carbon::parse($request->string('from')->toString())->startOfDay());
        }

        if ($request->filled('to')) {
            $query->where('spent_on', '<=', Carbon::parse($request->string('to')->toString())->endOfDay());
        }

        if ($request->filled('category_id')) {
            $query->where('expense_category_id', $request->integer('category_id'));
        }

        if ($request->filled('q')) {
            $term = '%'.addcslashes($request->string('q')->toString(), '%_\\').'%';

            $query->where(static fn (Builder $query) => $query
                ->where('description', 'like', $term)
                ->orWhere('reference', 'like', $term)
                ->orWhere('note', 'like', $term));
        }

        $total = (int) (clone $query)->sum('amount');

        $expenses = $query->with(['category', 'recordedBy:id,name'])
            ->orderByDesc('spent_on')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return ExpenseResource::collection($expenses)->additional(['meta' => ['total_amount' => $total]]);
    }

    public function show(Expense $expense): ExpenseResource
    {
        return new ExpenseResource($expense->load(['category', 'recordedBy:id,name']));
    }

    public function store(StoreExpenseRequest $request): JsonResponse
    {
        $expense = new Expense($request->validated());
        $expense->user_id = $this->authenticatedUser($request)->id;
        $expense->save();

        return ExpenseResource::make($expense->load(['category', 'recordedBy:id,name']))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateExpenseRequest $request, Expense $expense): ExpenseResource
    {
        $expense->fill($request->validated())->save();

        return new ExpenseResource($expense->refresh()->load(['category', 'recordedBy:id,name']));
    }

    public function destroy(Expense $expense): JsonResponse
    {
        $expense->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
