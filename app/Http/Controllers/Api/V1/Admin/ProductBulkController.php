<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\BulkProductRequest;
use App\Services\Catalog\BulkProductEditor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;

class ProductBulkController extends Controller
{
    /**
     * Apply one change to up to 500 products. Requires `products.update`;
     * deleting also needs `products.delete`, and changing stock
     * `inventory.adjust`.
     */
    public function __invoke(BulkProductRequest $request, BulkProductEditor $editor): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $action = $request->string('action')->toString();

        $extra = match ($action) {
            'delete' => PermissionName::ProductsDelete,
            'stock' => PermissionName::InventoryAdjust,
            default => null,
        };

        if ($extra !== null && ! $user->can($extra->value)) {
            throw new AuthorizationException("This needs the {$extra->value} permission as well.");
        }

        /** @var list<int> $ids */
        $ids = array_map('intval', (array) $request->input('ids'));

        /** @var array<string, mixed> $payload */
        $payload = $request->safe()->only(['status', 'flag', 'mode', 'value']);

        $count = $editor->apply($action, $ids, $payload, $user);

        return response()->json(['data' => ['action' => $action, 'products' => $count]]);
    }
}
