<?php

use App\Http\Controllers\Api\TokenController;
use Illuminate\Support\Facades\Route;

/*
 * The panel's own API under /api/v1 (E-165, E-261). No session, no
 * cookies, no CSRF: every request brings its token. Every route needs
 * api.token, a rate limit and, except for /token, a right; the test
 * RouteHardeningTest checks this.
 *
 * Within v1 fields and endpoints are only added; removing or changing
 * the meaning of one needs v2.
 */
Route::middleware('api.token')->name('api.')->group(function () {
    Route::get('/token', TokenController::class)->middleware('throttle:api-read')->name('token');
});
