<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\MoveCategoryRequest;
use App\Http\Requests\Api\V1\Admin\StoreCategoryRequest;
use App\Http\Requests\Api\V1\Admin\UpdateCategoryRequest;
use App\Http\Resources\Api\V1\Admin\CategoryResource;
use App\Models\Category;
use App\Services\Catalog\CategoryManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Categories, as the back office manages them.
 */
class CategoryController extends Controller
{
    public function __construct(protected CategoryManager $categories) {}

    /**
     * The whole tree, flattened. Requires `categories.view`.
     *
     * Each category is followed by its subcategories, and `depth` says how
     * far down it sits, so the list renders as an indented tree in one pass.
     * Not paginated: the tree is only meaningful whole.
     */
    public function index(): AnonymousResourceCollection
    {
        $categories = Category::tree()
            ->withDepth()
            ->defaultOrder()
            ->with('icon')
            ->withCount(['products', 'linkedProducts'])
            ->get();

        return CategoryResource::collection($categories);
    }

    /**
     * One category. Requires `categories.view`.
     */
    public function show(Category $category): CategoryResource
    {
        return new CategoryResource($category->load(['icon', 'banner'])->loadCount('products'));
    }

    /**
     * Create a category. Requires `categories.create`.
     */
    public function store(StoreCategoryRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $category = $this->categories->create($data);

        return CategoryResource::make($category->load(['icon', 'banner']))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Edit a category's details. Requires `categories.update`.
     */
    public function update(UpdateCategoryRequest $request, Category $category): CategoryResource
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        return new CategoryResource($this->categories->update($category, $data)->load(['icon', 'banner']));
    }

    /**
     * Move a category, with everything under it. Requires `categories.update`.
     *
     * Moving it inside itself answers `422 CATEGORY_CYCLE`.
     */
    public function move(MoveCategoryRequest $request, Category $category): CategoryResource
    {
        $parentId = $request->input('parent_id');
        $position = $request->input('position');

        return new CategoryResource($this->categories->move(
            $category,
            $parentId === null ? null : (int) $parentId,
            $position === null ? null : (int) $position,
        ));
    }

    /**
     * Delete a category. Requires `categories.delete`. It must be empty -
     * no subcategories, no products - or the answer is
     * `409 CATEGORY_NOT_EMPTY`.
     */
    public function destroy(Category $category): JsonResponse
    {
        $this->categories->delete($category);

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }
}
