<?php

namespace App\Http\Resources\Api\V1\Admin;

use App\Models\ReportExport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A requested report file. The path on disk is never returned: the file is
 * fetched through the download endpoint, which checks who is asking.
 *
 * @mixin ReportExport
 */
class ReportExportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'format' => $this->format,
            'status' => $this->status,
            'row_count' => $this->row_count,
            'size_bytes' => $this->size_bytes,
            'error' => $this->error,
            'is_downloadable' => $this->isDownloadable(),
            'requested_by' => $this->whenLoaded('requestedBy', fn () => $this->requestedBy?->name),
            'completed_at' => $this->completed_at,
            'expires_at' => $this->expires_at,
            'created_at' => $this->created_at,
        ];
    }
}
