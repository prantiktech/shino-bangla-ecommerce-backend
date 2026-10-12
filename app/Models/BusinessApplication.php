<?php

namespace App\Models;

use App\Enums\BusinessApplicationStatus;
use App\Enums\BusinessType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A business asking to buy wholesale, from the public form.
 *
 * Its trade licence and national ID files are {@see BusinessApplicationDocument}s
 * on the private disk, reachable only through the back office.
 *
 * @property int $id
 * @property string $business_name
 * @property BusinessType $business_type
 * @property string $trade_license_number
 * @property string|null $bin_tin
 * @property string $business_address
 * @property int|null $district_id
 * @property string|null $interested_in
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
