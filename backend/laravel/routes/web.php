<?php

use App\Http\Controllers\OAuthLoginController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Login web exclusivo para el flujo OAuth del conector MCP (bajo /oauth/* para no chocar con /login de Next.js)
Route::get('/oauth/login', [OAuthLoginController::class, 'show'])->name('login');
Route::post('/oauth/login', [OAuthLoginController::class, 'login'])->name('oauth.login.submit');
Route::post('/oauth/logout', [OAuthLoginController::class, 'logout'])->name('oauth.logout');
