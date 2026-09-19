<?php

namespace App\Services\Settings;

use App\Enums\CacheNamespace;
use App\Enums\SettingKey;
use App\Services\Cache\CacheVersion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Reads and writes the store-wide settings.
 *
 * Settings are read on almost every storefront request - the VAT fallback, the
 * payment methods on offer - so the whole map is cached as one entry and
 * rebuilt only after an administrator changes something.
 */
class SettingsRepository
{
    protected const string TABLE = 'settings';

    public function __construct(protected CacheVersion $versions) {}

    /**
     * Every setting, keyed by name, with defaults filled in.
     *
     * @return array<string, string|int|bool|null>
     */
    public function all(): array
    {
        /** @var array<string, string|int|bool|null> */
        return Cache::rememberForever(
            $this->versions->key('settings', CacheNamespace::Settings),
            fn (): array => $this->load(),
        );
    }

    /**
     * The settings the storefront may read without signing in.
     *
     * @return array<string, string|int|bool|null>
     */
    public function publicValues(): array
    {
        $public = array_filter(SettingKey::cases(), static fn (SettingKey $key): bool => $key->isPublic());

        return array_intersect_key($this->all(), array_flip(array_map(
            static fn (SettingKey $key): string => $key->value,
            $public,
        )));
    }

    public function get(SettingKey $key): string|int|bool|null
    {
        return $this->all()[$key->value] ?? $key->default();
    }

    public function string(SettingKey $key): ?string
    {
        $value = $this->get($key);

        return $value === null ? null : (string) $value;
    }

    public function integer(SettingKey $key): int
    {
        return (int) $this->get($key);
    }

    public function boolean(SettingKey $key): bool
    {
        return (bool) $this->get($key);
    }

    /**
     * Save new values, returning what actually changed.
     *
     * Values equal to the current ones are skipped, so the activity log records
     * only real changes and an unchanged save does not flush the cache.
     *
     * @param  array<string, mixed>  $values  validated values, keyed by setting name
     * @return array{old: array<string, mixed>, attributes: array<string, mixed>}
     */
    public function update(array $values): array
    {
        $current = $this->all();
        $changes = ['old' => [], 'attributes' => []];

        foreach ($values as $name => $value) {
            $key = SettingKey::tryFrom($name);

            if ($key === null) {
                continue;
            }

            $value = $this->cast($key, $value);

            if ($value === ($current[$name] ?? null)) {
                continue;
            }

            $changes['old'][$name] = $current[$name] ?? null;
            $changes['attributes'][$name] = $value;
        }

        if ($changes['attributes'] === []) {
            return $changes;
        }

        DB::transaction(function () use ($changes): void {
            $now = now();

            DB::table(self::TABLE)->upsert(
                array_map(
                    static fn (string $name, mixed $value): array => [
                        'key' => $name,
                        'value' => json_encode($value, JSON_THROW_ON_ERROR),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    array_keys($changes['attributes']),
                    array_values($changes['attributes']),
                ),
                ['key'],
                ['value', 'updated_at'],
            );

            $this->versions->bump(CacheNamespace::Settings);
        });

        return $changes;
    }

    /**
     * Read the stored values and lay them over the defaults.
     *
     * @return array<string, string|int|bool|null>
     */
    protected function load(): array
    {
        $stored = DB::table(self::TABLE)->pluck('value', 'key');
        $settings = [];

        foreach (SettingKey::cases() as $key) {
            $raw = $stored->get($key->value);

            $settings[$key->value] = is_string($raw)
                ? $this->cast($key, json_decode($raw, true))
                : $key->default();
        }

        return $settings;
    }

    protected function cast(SettingKey $key, mixed $value): string|int|bool|null
    {
        $type = $key->type();

        if ($value === null || $value === '') {
            return str_starts_with($type, '?') ? null : $key->default();
        }

        return match (ltrim($type, '?')) {
            'int' => is_numeric($value) ? (int) $value : $key->default(),
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            default => is_scalar($value) ? (string) $value : $key->default(),
        };
    }
}
