<?php

namespace App\Models;

use App\Enums\ExportStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A report somebody asked for as a file.
 *
 * The file is built in the background and deleted after a week: a spreadsheet
 * of every sale the shop has made is not something to leave lying on disk.
 *
 * @property int $id
 * @property string $type
 * @property string $format
 * @property ExportStatus $status
 * @property array<string, mixed>|null $filters
 * @property string|null $disk
 * @property string|null $path
 * @property int|null $size_bytes
 * @property int|null $row_count
 * @property string|null $error
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property \Illuminate\Support\Carbon|null $expires_at
 */
#[Fillable(['type', 'format', 'filters'])]
class ReportExport extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ExportStatus::class,
            'filters' => 'array',
            'size_bytes' => 'integer',
            'row_count' => 'integer',
            'completed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function isDownloadable(): bool
    {
        return $this->status === ExportStatus::Ready
            && $this->path !== null
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
