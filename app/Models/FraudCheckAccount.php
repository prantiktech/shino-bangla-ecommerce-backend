<?php

namespace App\Models;

use App\Enums\FraudProviderName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * One fraud-check service as the owner has set it up: whether staff may ask
 * it, and the keys it issued.
 *
 * `credentials` is encrypted with the application key before it is written,
 * and `$hidden` keeps it out of any array or JSON this model is turned into.
 *
 * @property int $id
 * @property FraudProviderName $provider
 * @property bool $is_enabled
 * @property array<string, string>|null $credentials
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class FraudCheckAccount extends Model
{
    /**
     * @var list<string>
     */
    protected $hidden = ['credentials'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'provider' => FraudProviderName::class,
            'is_enabled' => 'boolean',
            'credentials' => 'encrypted:array',
        ];
    }

    /**
     * The account for a provider, created switched off the first time anyone
     * asks.
     */
    public static function for(FraudProviderName $provider): self
    {
        $existing = self::query()->where('provider', $provider->value)->first();

        if ($existing !== null) {
            return $existing;
        }

        $account = (new self)->forceFill(['provider' => $provider, 'is_enabled' => false]);

        try {
            $account->save();
        } catch (UniqueConstraintViolationException) {
            return self::query()->where('provider', $provider->value)->firstOrFail();
        }

        return $account;
    }

    /**
     * The provider staff are asking right now: switched on and set up.
     */
    public static function active(): ?self
    {
        return self::query()
            ->where('is_enabled', true)
            ->orderBy('id')
            ->get()
            ->first(static fn (self $account): bool => $account->isConfigured());
    }

    public function credential(string $key): ?string
    {
        $value = $this->credentials[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function isConfigured(): bool
    {
        foreach (array_keys($this->provider->credentialFields()) as $key) {
            if ($this->credential($key) === null) {
                return false;
            }
        }

        return true;
    }
}
