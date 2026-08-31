<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| This application is an API only backend. Nothing is served here: the health
| check lives at /up and the OpenAPI documentation at /docs/api. The route file
| is kept so that the "login" route name expected by Laravel's guest redirect
| resolves rather than throwing during exception rendering.
|
*/

Route::get('/login', fn () => response()->json([
    'message' => 'Authentication is required to access this resource.',
    'code' => 'UNAUTHENTICATED',
], 401))->name('login');
