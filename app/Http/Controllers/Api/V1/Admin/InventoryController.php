<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\ActivityLogName;
use App\Enums\SettingKey;
use App\Enums\StockMovementType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StockAdjustmentRequest;
use App\Http\Resources\Api\V1\Admin\InventoryItemResource;
use App\Http\Resources\Api\V1\Admin\StockMovementResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\StockService;
use App\Services\Settings\SettingsRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * Stock levels, their history, and corrections to them.
 */
class InventoryController extends Controller
{
    public function __construct(protected SettingsRepository $settings) {}

    /**
     * Every variant with its stock, lowest first. Requires `inventory.view`.
     *
     * Filters: `q` (SKU or product name), `status` (`out`, `low`, `in`),
     * `category_id` (includes subcategories). `sort`: `stock` (default),
     * `sku`.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $threshold = $this->settings->integer(SettingKey::LowStockThreshold);

        $query = ProductVariant::query()
            ->whereIn('product_id', Product::query()->select('id'))
            ->with(['product:id,name,status', 'optionValues']);

        if ($request->filled('q')) {
            $term = '%'.addcslashes($request->string('q')->toString(), '%_\\').'%';
            $query->where(static fn (Builder $query) => $query
                ->where('sku', 'like', $term)
                ->orWhereIn('product_id', Product::query()->where('name', 'like', $term)->select('id')));
        }

        match ($request->string('status')->toString()) {
            'out' => $query->where('stock', '<=', 0),
            'low' => $query->where('stock', '>', 0)->whereRaw('stock <= coalesce(low_stock_threshold, ?)', [$threshold]),
            'in' => $query->whereRaw('stock > coalesce(low_stock_threshold, ?)', [$threshold]),
            default => null,
        };

        if ($request->filled('category_id')) {
            $query->whereIn('product_id', Product::query()
                ->whereIn('category_id', Category::tree()->whereDescendantOrSelf($request->integer('category_id'))->select('id'))
                ->select('id'));
        }

        $request->string('sort')->toString() === 'sku'
            ? $query->orderBy('sku')
            : $query->orderBy('stock')->orderBy('id');

        return InventoryItemResource::collection($query->paginate($this->perPage($request)));
    }

    /**
     * Totals for the inventory screen: units on hand, their value at cost,
     * and how many variants are low or out. Requires `inventory.view`.
     *
     * `stock_value` counts only variants with a cost price; `uncosted_variants`
     * says how many have none, so the figure is never silently incomplete.
     */
    public function summary(): JsonResponse
    {
        $threshold = $this->settings->integer(SettingKey::LowStockThreshold);

        $row = DB::table('product_variants')
            ->whereNull('deleted_at')
            ->where('is_active', true)
            ->whereIn('product_id', Product::query()->select('id'))
            ->selectRaw('count(*) as variants')
            ->selectRaw('coalesce(sum(case when stock > 0 then stock else 0 end), 0) as units')
            ->selectRaw('coalesce(sum(case when stock > 0 and cost_price is not null then stock * cost_price else 0 end), 0) as stock_value')
            ->selectRaw('sum(case when cost_price is null then 1 else 0 end) as uncosted')
            ->selectRaw('sum(case when stock <= 0 then 1 else 0 end) as out_of_stock')
            ->selectRaw('sum(case when stock > 0 and stock <= coalesce(low_stock_threshold, ?) then 1 else 0 end) as low_stock', [$threshold])
            ->first();

        return response()->json(['data' => [
            'variants' => (int) ($row->variants ?? 0),
            'units_in_stock' => (int) ($row->units ?? 0),
            'stock_value' => (int) ($row->stock_value ?? 0),
            'uncosted_variants' => (int) ($row->uncosted ?? 0),
            'low_stock' => (int) ($row->low_stock ?? 0),
            'out_of_stock' => (int) ($row->out_of_stock ?? 0),
        ]]);
    }

    /**
     * Stock history, newest first. Requires `inventory.view`.
     *
     * Filters: `variant_id`, `type` (initial, purchase, adjustment, import,
     * sale, cancel_release, return), `from`, `to` (dates).
     */
    public function movements(Request $request): AnonymousResourceCollection
    {
        $type = StockMovementType::tryFrom($request->string('type')->toString());

        $movements = StockMovement::query()
            ->with(['variant:id,sku', 'user:id,name'])
            ->when($request->filled('variant_id'), fn (Builder $query) => $query->where('product_variant_id', $request->integer('variant_id')))
            ->when($type !== null, fn (Builder $query) => $query->where('type', $type))
            ->when($request->filled('from'), fn (Builder $query) => $query->where('created_at', '>=', $request->date('from')?->startOfDay()))
            ->when($request->filled('to'), fn (Builder $query) => $query->where('created_at', '<=', $request->date('to')?->endOfDay()))
            ->latest('id')
            ->paginate($this->perPage($request));

        return StockMovementResource::collection($movements);
    }

    /**
     * Correct a variant's stock - a stocktake, damage, loss. Requires
     * `inventory.adjust`. Taking stock below zero answers
     * `409 INSUFFICIENT_STOCK`.
     */
    public function adjust(StockAdjustmentRequest $request, StockService $stock, AuditLogger $audit): InventoryItemResource
    {
        $variantId = $request->integer('variant_id');
        $quantity = $request->integer('quantity');
        $note = $request->string('note')->toString();
        $user = $this->authenticatedUser($request);
        $before = (int) ProductVariant::query()->whereKey($variantId)->value('stock');

        $request->string('mode')->toString() === 'set'
            ? $stock->setTo($variantId, $quantity, StockMovementType::Adjustment, note: $note, user: $user)
            : $stock->apply([$variantId => $quantity], StockMovementType::Adjustment, note: $note, user: $user);

        $variant = ProductVariant::query()->with(['product:id,name,status', 'optionValues'])->findOrFail($variantId);

        if ($variant->stock !== $before) {
            $audit->record(
                ActivityLogName::Admin,
                'stock_adjusted',
                "Stock of {$variant->sku} changed from {$before} to {$variant->stock}",
                subject: $variant,
                changes: ['old' => ['stock' => $before], 'attributes' => ['stock' => $variant->stock]],
                properties: ['note' => $note],
                causer: $user,
            );
        }

        return new InventoryItemResource($variant);
    }
}
