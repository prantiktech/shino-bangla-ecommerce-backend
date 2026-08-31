<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Every endpoint lives under an explicit version prefix. When a breaking change
| is needed, add routes/api/v2.php and register it alongside v1 here, rather
| than changing v1 under a shipped frontend's feet.
|
*/

Route::prefix('v1')
    ->name('api.v1.')
    ->group(base_path('routes/api/v1.php'));
