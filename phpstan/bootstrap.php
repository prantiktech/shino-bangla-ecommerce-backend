<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;

/*
|--------------------------------------------------------------------------
| PHPStan bootstrap
|--------------------------------------------------------------------------
|
| Larastan defines LARAVEL_VERSION from a booted application, in a bootstrap
| file PHPStan runs after it has restored the result cache. Restoring a warm
| cache asks the stub file providers about any changed file, and Larastan's stub
| extension dies there on the still-undefined constant - so `phpstan analyse`
| fails on the second run onwards, on every edit.
|
| Defining it here, straight off the framework class and without booting
| anything, makes the analysis deterministic whether the cache is warm or cold.
| It has to be loaded through `--autoload-file`, which PHPStan honours before
| the cache is touched; `bootstrapFiles` in phpstan.neon is already too late.
| `composer analyse` passes that flag, which is why it is the way to run this.
|
*/

if (! defined('LARAVEL_VERSION')) {
    define('LARAVEL_VERSION', Application::VERSION);
}
