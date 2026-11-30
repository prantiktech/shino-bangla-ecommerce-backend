<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\BusinessApplication;
use App\Models\BusinessApplicationDocument;
use App\Models\BusinessApplicationProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A business application as staff see it.
 *
 * Each document comes with a `url` into the back office, not a public link:
 * opening it needs the same bearer token and `business-applications.view`.
 *
 * @mixin BusinessApplication
 */
class BusinessApplicationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'business' => [
                'name' => $this->business_name,
                'type' => $this->business_type,
                'type_label' => $this->business_type?->label(),
                'trade_license_number' => $this->trade_license_number,
                'bin_tin' => $this->bin_tin,
                'address' => $this->business_address,
                'district_id' => $this->district_id,
                'district' => $this->whenLoaded('district', fn () => $this->district?->name),
                'interested_in' => $this->interested_in,
                'brand_id' => $this->brand_id,
                // Null: any suitable brand.
                'brand_preference' => $this->whenLoaded('brand', fn () => $this->brand?->name),
            ],
            'contact' => [
                'name' => $this->contact_name,
                'designation' => $this->designation,
                'phone' => $this->phone,
                'email' => $this->email,
                'alternate_phone' => $this->alternate_phone,
            ],
            // Picked from the shop. `slug` is null once the product is deleted.
            'products_count' => $this->whenCounted('products'),
            'products' => $this->whenLoaded('products', fn () => $this->products->map(fn (BusinessApplicationProduct $row): array => [
                'id' => $row->product_id,
                'name' => $row->product_name,
                'slug' => $row->relationLoaded('product') && $row->product !== null && ! $row->product->trashed() ? $row->product->slug : null,
            ])->all()),
            'message' => $this->message,
            'documents_count' => $this->whenCounted('documents'),
            'documents' => $this->whenLoaded('documents', fn () => $this->documents->map(fn (BusinessApplicationDocument $document): array => [
                'id' => $document->id,
                'type' => $document->type,
                'label' => $document->type->label(),
                'original_name' => $document->original_name,
                'mime_type' => $document->mime_type,
                'size_bytes' => $document->size_bytes,
                'url' => route('api.v1.admin.business-applications.documents.show', [$this->id, $document->id]),
            ])->all()),
            'admin_note' => $this->admin_note,
            'reviewed_by' => $this->whenLoaded('reviewer', fn () => $this->reviewer?->name),
            'reviewed_at' => $this->reviewed_at,
            'customer_id' => $this->user_id,
            'created_at' => $this->created_at,
        ];
    }
}
