<?php

use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\CustomerWriteController;
use App\Http\Controllers\Api\PackageController;
use App\Http\Controllers\Api\PaymentNoticeController;
use App\Http\Controllers\Api\SiteController;
use App\Http\Controllers\Api\StatusController;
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

    // Reading (E-261). IDs are ULIDs; anything else is a 404.
    Route::middleware('throttle:api-read')->group(function () {
        Route::middleware('api.ability:customers:read')->group(function () {
            Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
            Route::get('/customers/{customer}', [CustomerController::class, 'show'])->whereUlid('customer')->name('customers.show');
        });
        Route::middleware('api.ability:sites:read')->group(function () {
            Route::get('/customers/{customer}/sites', [CustomerController::class, 'sites'])->whereUlid('customer')->name('customers.sites');
            Route::get('/sites', [SiteController::class, 'index'])->name('sites.index');
            Route::get('/sites/{site}', [SiteController::class, 'show'])->whereUlid('site')->name('sites.show');
        });
        Route::middleware('api.ability:packages:read')->group(function () {
            Route::get('/packages', [PackageController::class, 'index'])->name('packages.index');
            Route::get('/packages/{package}', [PackageController::class, 'show'])->whereUlid('package')->name('packages.show');
        });
        // Servers and alerts for the operator's own displays (E-272).
        Route::get('/status', StatusController::class)->middleware('api.ability:status:read')->name('status');
    });

    // Creating and changing customers (E-266); deleting stays in the panel.
    Route::middleware(['throttle:api-write', 'api.ability:customers:write'])->group(function () {
        Route::post('/customers', [CustomerWriteController::class, 'store'])->name('customers.store');
        Route::patch('/customers/{customer}', [CustomerWriteController::class, 'update'])->whereUlid('customer')->name('customers.update');
    });

    // Payment notice of a customer (E-263).
    Route::middleware(['throttle:api-write', 'api.ability:payment-notices:write'])->group(function () {
        Route::put('/customers/{customer}/payment-notice', [PaymentNoticeController::class, 'update'])->whereUlid('customer')->name('customers.payment-notice.update');
        Route::delete('/customers/{customer}/payment-notice', [PaymentNoticeController::class, 'destroy'])->whereUlid('customer')->name('customers.payment-notice.destroy');
    });
});
