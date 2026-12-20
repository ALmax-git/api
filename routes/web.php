<?php

use App\Http\Controllers\OAuthLoginController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/login', [OAuthLoginController::class, 'create'])->middleware('guest')->name('login');
Route::post('/login', [OAuthLoginController::class, 'store'])->middleware(['guest', 'throttle:oauth-login'])->name('login.store');
Route::post('/logout', [OAuthLoginController::class, 'destroy'])->middleware('auth')->name('logout');

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
])->group(function () {
    Route::get('/dashboard', function () {
        return view('dashboard');
    })->name('dashboard');
});
