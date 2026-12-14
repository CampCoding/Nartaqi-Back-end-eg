<?php

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\QrRedirectController;

Route::get('/', function () {
    return view('welcome');
});

// Printed book QR codes. Public (no auth); no session/cookies so a scan stays a single cheap lookup.
Route::get('/q/{serial}', QrRedirectController::class)
    ->middleware('throttle:' . config('qr.per_minute') . ',1')
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
    ])
    ->name('qr.redirect');

