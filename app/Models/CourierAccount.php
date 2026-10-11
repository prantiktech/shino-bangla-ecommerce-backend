<?php

namespace App\Models;

use App\Enums\CourierName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * One courier as the owner has set it up: whether it is offered, whether it
 * talks to the courier's test server, and the keys the courier issued.
 *
 * `credentials` is encrypted with the application key before it is written,
 * and `$hidden` keeps it out of any array or JSON this model is turned into.
 *
 * @property int $id
 * @property CourierName $courier
 * @property bool $is_enabled
 * @property bool $is_sandbox
 * @property array<string, string>|null $credentials
 * @property array<string, mixed>|null $options
 * @property string $webhook_secret
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class CourierAccount extends Model
{
    /**
     * @var list<string>
     */
    protected $hidden = ['credentials', 'webhook_secret'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'courier' => CourierName::class,
            'is_enabled' => 'boolean',
            'is_sandbox' => 'boolean',
            'credentials' => 'encrypted:array',
            'options' => 'array',
        ];
    }

    /**
     * The account for a courier, created switched off the first time anyone
     * asks. It is saved straight away so that its webhook secret - which the
     * owner copies into the courier's panel - is the same on every visit.
     */
    public static function for(CourierName $courier): self
    {
        $existing = self::query()->where('courier', $courier->value)->first();

        if ($existing !== null) {
            return $existing;
        }

        $account = (new self)->forceFill([
            'courier' => $courier,
            'is_enabled' => false,
            'is_sandbox' => $courier->supportsSandbox(),
            'webhook_secret' => Str::random(40),
        ]);

        try {
            $account->save();
        } catch (UniqueConstraintViolationException) {
            // Two first visits at once: the other one's row stands.
            return self::query()->where('courier', $courier->value)->firstOrFail();
        }

        return $account;
    }

    public function credential(string $key): ?string
    {
        $value = $this->credentials[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function option(string $key): mixed
    {
        return $this->options[$key] ?? null;
    }

    /**
     * Every key the courier needs has been entered, and every required choice
     * made.
     */
    public function isConfigured(): bool
    {
        foreach (array_keys($this->courier->credentialFields()) as $key) {
            if ($this->credential($key) === null) {
                return false;
            }
        }

        foreach ($this->courier->optionFields() as $key => $field) {
            if ($field['required'] && blank($this->option($key))) {
                return false;
            }
        }

        return true;
    }

    public function isUsable(): bool
    {
        return $this->is_enabled && $this->isConfigured();
    }
}
