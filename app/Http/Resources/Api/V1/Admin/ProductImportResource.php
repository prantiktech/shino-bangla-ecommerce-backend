<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\ProductImport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A spreadsheet import. Poll until `status` is `completed` or `failed`.
 * `errors` lists refused rows by their row number in the file.
 *
 * @mixin ProductImport
 */
class ProductImportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status->value,
            'file' => $this->original_name,
            'total_rows' => $this->total_rows,
            'products_created' => $this->products_created,
            'products_updated' => $this->products_updated,
            'rows_failed' => $this->rows_failed,
            'errors' => $this->errors ?? [],
            'started_at' => $this->started_at?->toAtomString(),
            'finished_at' => $this->finished_at?->toAtomString(),
            'created_at' => $this->created_at?->toAtomString(),
        ];
    }
}
