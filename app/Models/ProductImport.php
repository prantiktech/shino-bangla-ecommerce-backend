<?php

namespace App\Models;

use App\Enums\ProductImportStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A spreadsheet of products being imported in the background.
 *
 * @property int $id
 * @property ProductImportStatus $status
 * @property string $original_name
 * @property string $file_path
 * @property int $total_rows
 * @property int $products_created
 * @property int $products_updated
 * @property int $rows_failed
 * @property list<array{row: int, sku: string|null, messages: list<string>}>|null $errors
 * @property int|null $user_id
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 * @property \Illuminate\Support\Carbon|null $created_at
 */
#[Fillable(['status', 'original_name', 'file_path', 'user_id'])]
class ProductImport extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'pending',
        'total_rows' => 0,
        'products_created' => 0,
        'products_updated' => 0,
        'rows_failed' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ProductImportStatus::class,
            'errors' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
