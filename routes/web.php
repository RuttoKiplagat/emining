<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes — Emining AMS SPA
|--------------------------------------------------------------------------
|
| All non-API routes are handled by the Vue SPA. The Blade template at
| resources/views/app.blade.php bootstraps the Vue 3 application.
|
*/

Route::get('/{any}', function () {
    return view('app');
})->where('any', '^(?!api).*$');
