<?php

namespace App\Models;

use App\Enums\ExportStatus;
use App\Enums\ReportType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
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

    /**
     * Whether the file carries a profit column. `filters.profit` records
     * whether the person who asked held `profit.view`; files made before that
     * flag existed were built with profit, so a missing flag counts as yes.
     */
    public function includesProfit(): bool
    {
        $type = ReportType::tryFrom($this->type);

        return $type !== null && $type->showsProfit() && ($this->filters['profit'] ?? true) !== false;
    }

    /**
     * Files without a profit column: what a reader lacking `profit.view` may
     * list and download. Mirrors {@see includesProfit()}.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithoutProfit(Builder $query): void
    {
        $profitTypes = array_values(array_map(
            static fn (ReportType $type): string => $type->value,
            array_filter(ReportType::cases(), static fn (ReportType $type): bool => $type->showsProfit()),
        ));

        // The JSON path goes on the underlying query: Larastan only knows the
        // model's own columns, and `filters->profit` is a key inside one.
        $query->where(static function (Builder $query) use ($profitTypes): void {
            $query->whereNotIn('type', $profitTypes);
            $query->getQuery()->orWhere('filters->profit', false);
        });
    }

    public function isDownloadable(): bool
    {
        return $this->status === ExportStatus::Ready
            && $this->path !== null
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
