<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| The frontend has been decoupled into a standalone Vue SPA.
| This backend is now an API-only Laravel service.
|
*/

Route::get('/', function () {
    return response()->json([
        'name' => 'Emining Training Institute AMS API',
        'status' => 'active',
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173')
    ]);
});
