<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * A staff role, as the store owner created it.
 *
 * Deleting one only marks it deleted, like every delete in the API. Spatie
 * resolves roles through `config('permission.models.role')`, which points
 * here, so a deleted role is invisible to permission checks as well as to the
 * endpoints. Its name becomes free for a new role to use.
 *
 * Always import this class rather than Spatie's: a query started on Spatie's
 * class does not know about deletion and would return deleted roles.
 */
class Role extends SpatieRole
{
    use SoftDeletes;
}
