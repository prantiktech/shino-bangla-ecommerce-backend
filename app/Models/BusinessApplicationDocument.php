<?php

namespace App\Models;

use App\Enums\BusinessDocumentType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One file attached to a business application: a trade licence page or one
 * side of the national ID card. `path` is on the private disk; there is no
 * public link to it.
 *
 * @property int $id
 * @property int $business_application_id
 * @property BusinessDocumentType $type
 * @property string $path
 * @property string $original_name
 * @property string $mime_type
 * @property int $size_bytes
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class BusinessApplicationDocument extends Model
{
    public const null UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $hidden = ['path'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => BusinessDocumentType::class,
            'size_bytes' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<BusinessApplication, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(BusinessApplication::class, 'business_application_id');
    }
}
