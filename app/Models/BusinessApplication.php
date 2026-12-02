<?php

namespace App\Models;

use App\Enums\BusinessApplicationStatus;
use App\Enums\BusinessType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A B2B quotation request from the public form (until 2026-11-30, a wholesale
 * application: those rows keep their business type, licence, address and
 * identity documents; new requests leave them empty).
 *
 * Its files are {@see BusinessApplicationDocument}s on the private disk,
 * reachable only through the back office.
 *
 * @property int $id
 * @property string|null $business_name
 * @property BusinessType|null $business_type
 * @property string|null $trade_license_number
 * @property string|null $bin_tin
 * @property string|null $business_address
 * @property int|null $district_id
 * @property string|null $interested_in
 * @property int|null $brand_id
 * @property string $contact_name
 * @property string|null $designation
 * @property string $phone
 * @property string|null $email
 * @property string|null $alternate_phone
 * @property string|null $message
 * @property BusinessApplicationStatus $status
 * @property string|null $admin_note
 * @property int|null $reviewed_by
 * @property \Illuminate\Support\Carbon|null $reviewed_at
 * @property int|null $user_id
 * @property string|null $ip_hash
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class BusinessApplication extends Model
{
    use SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => BusinessApplicationStatus::New->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'business_type' => BusinessType::class,
            'status' => BusinessApplicationStatus::class,
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<BusinessApplicationDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(BusinessApplicationDocument::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function district(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'district_id');
    }

    /**
     * The products the buyer picked, in the order they picked them.
     *
     * @return HasMany<BusinessApplicationProduct, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(BusinessApplicationProduct::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The brand the buyer prefers; none means any suitable brand. No longer
     * asked on the form since 2026-11-30 (the product picker replaced it).
     *
     *
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }

    /**
     * The applicant's account, if they were signed in.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
