<?php

namespace App\Services\Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

/**
 * The short name an activity log entry's record goes by - `order`, `user`,
 * `product` - and the values it may be stored under.
 *
 * Only the catalogue models have a morph alias, so the log stores most
 * records by class name (`App\Models\Order`) and a few by alias (`product`).
 * Callers should not have to know which: they ask for `order`, and get every
 * entry about that order whichever way it was written. A class name is still
 * understood, so links built from older responses keep working.
 *
 * Stored rows are never rewritten - adding aliases for User would also
 * change what tokens and role assignments are written under, which is why
 * the morph map leaves it out.
 */
class SubjectType
{
    /**
     * What to call a stored subject type in a response.
     */
    public static function nameOf(string $stored): string
    {
        if (! class_exists($stored)) {
            return $stored;
        }

        $alias = array_search($stored, Relation::morphMap(), true);

        return is_string($alias) ? $alias : Str::snake(class_basename($stored));
    }

    /**
     * Every value a record of this type may be stored under, for a query.
     *
     * @return list<string>
     */
    public static function storedValues(string $name): array
    {
        $class = Relation::getMorphedModel($name) ?? self::modelClass($name);

        if ($class === null) {
            return [$name];
        }

        $alias = array_search($class, Relation::morphMap(), true);

        return array_values(array_unique(array_filter([$name, $class, is_string($alias) ? $alias : null])));
    }

    /**
     * The model a name or class name refers to, if there is one.
     */
    protected static function modelClass(string $name): ?string
    {
        $class = str_contains($name, '\\') ? ltrim($name, '\\') : 'App\\Models\\'.Str::studly($name);

        return class_exists($class) && is_subclass_of($class, Model::class) ? $class : null;
    }
}
