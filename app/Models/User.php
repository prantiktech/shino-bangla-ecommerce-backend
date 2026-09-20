<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Enums\PermissionName;
use App\Enums\RoleName;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\NewAccessToken;
use Spatie\Permission\Guard;
use Spatie\Permission\Traits\HasRoles;

/**
 * Both shoppers and staff are users. What separates them is the roles they
 * hold: a shopper carries the "customer" role and no permissions, while staff
 * carry one or more back office roles.
 *
 * Deleting a user only marks it deleted. A deleted user cannot sign in, is
 * left out of every query, and no longer holds on to its email address, phone
 * number or Google account - see the `live_*` columns in the migration.
 *
 * @property int $id
 * @property string $name
 * @property string|null $email
 * @property \Illuminate\Support\Carbon|null $email_verified_at
 * @property string|null $phone
 * @property \Illuminate\Support\Carbon|null $phone_verified_at
 * @property string|null $password
 * @property string|null $google_id
 * @property string|null $avatar_url
 * @property bool $is_active
 * @property \Illuminate\Support\Carbon|null $last_login_at
 * @property AccountType $account_type
 * @property int|null $customer_group_id
 * @property \Illuminate\Support\Carbon|null $customer_group_approved_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'google_id'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes;

    /**
     * Mirrors the column default, so a user created in this request reads the
     * same as one loaded from the database.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'account_type' => 'retail',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'account_type' => AccountType::class,
            'customer_group_approved_at' => 'datetime',
        ];
    }

    /**
     * Whether the account has proven it owns an email address or phone number,
     * by one-time code or through Google. Until then it cannot sign in.
     */
    public function hasVerifiedContact(): bool
    {
        return $this->email_verified_at !== null || $this->phone_verified_at !== null;
    }

    /**
     * Where text messages for this account go.
     */
    public function routeNotificationForSms(): ?string
    {
        return $this->phone_verified_at !== null ? $this->phone : null;
    }

    /**
     * @return HasMany<Address, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    /**
     * The pricing group this account has been placed in, if any.
     *
     * Membership only counts once approved; read prices through
     * {@see \App\Services\Pricing\CustomerGroupResolver}, never this relation
     * directly.
     *
     * @return BelongsTo<CustomerGroup, $this>
     */
    public function customerGroup(): BelongsTo
    {
        return $this->belongsTo(CustomerGroup::class);
    }

    /**
     * The guard that roles and permissions are stored against.
     *
     * Never read `config('auth.defaults.guard')` for this. The `auth:sanctum`
     * middleware calls `Auth::shouldUse('sanctum')`, which rewrites that config
     * value for the rest of the request — so the same expression yields "web"
     * in a console command and "sanctum" inside a request, and rows written
     * during a request would be invisible to every check made outside one.
     *
     * Resolving it from the model instead is stable in both contexts: it is the
     * guard whose provider serves this model.
     */
    public static function permissionGuard(): string
    {
        return Guard::getDefaultName(static::class);
    }

    /**
     * Mint a bearer token for this user.
     *
     * Tokens carry the '*' ability on purpose: authorisation in this
     * application is decided by the user's permissions at the moment of the
     * request, so a revoked permission takes effect immediately rather than at
     * the holder's next sign in. Narrower abilities are reserved for tokens
     * issued to third party integrations.
     *
     * The expiry is written onto the token rather than left implicit. Sanctum
     * would enforce `sanctum.expiration` against `created_at` either way, but
     * only a stored `expires_at` can be reported back to the client, which
     * otherwise has no way to know when to sign in again.
     */
    public function issueAccessToken(?string $deviceName = null): NewAccessToken
    {
        $name = trim((string) $deviceName);
        $lifetime = config('sanctum.expiration');

        return $this->createToken(
            $name !== '' ? Str::limit($name, 255, '') : 'api',
            ['*'],
            is_numeric($lifetime) ? now()->addMinutes((int) $lifetime) : null,
        );
    }

    /**
     * Whether this user may sign in at all.
     *
     * Deactivating a user takes effect on their next request, not just at their
     * next sign in, because every authenticated route re-checks this flag.
     */
    public function isActive(): bool
    {
        return $this->is_active;
    }

    /**
     * Every permission this user effectively holds, as permission names.
     *
     * A super administrator bypasses gates rather than holding permission rows,
     * so it is expanded to the full set here. Without that, the frontend would
     * hide every control from the one account that can use all of them.
     *
     * @return list<string>
     */
    public function effectivePermissionNames(): array
    {
        if ($this->isSuperAdmin()) {
            return PermissionName::values();
        }

        /** @var list<string> */
        $names = $this->getAllPermissions()->pluck('name')->values()->all();

        return $names;
    }

    /**
     * Whether this user holds any back office role.
     *
     * Staff roles are created at runtime, so there is no fixed list to check
     * against: anything other than the shopper role is back office access.
     */
    public function isStaff(): bool
    {
        return $this->roles
            ->pluck('name')
            ->contains(static fn (string $name): bool => $name !== RoleName::Customer->value);
    }

    /**
     * The permissions from the given set that this user cannot pass on.
     *
     * Nobody may grant authority they do not hold themselves; without that
     * rule, `roles.create` alone would be equivalent to super administrator,
     * since its holder could mint a role carrying everything and take it.
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public function permissionsBeyondOwn(array $permissions): array
    {
        if ($this->isSuperAdmin()) {
            return [];
        }

        return array_values(array_diff($permissions, $this->effectivePermissionNames()));
    }

    /**
     * Whether this user is the unrestricted super administrator.
     */
    public function isSuperAdmin(): bool
    {
        return $this->hasRole(RoleName::SuperAdmin->value);
    }
}
