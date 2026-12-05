<?php

use App\Http\Controllers\Goodman\CheckoutController;
use App\Http\Controllers\Goodman\StoreDataController;
use App\Http\Controllers\Goodman\TelegramWebhookController;
use App\Http\Middleware\VerifyGoodmanApiToken;
use Illuminate\Support\Facades\Route;

Route::prefix('goodman')->group(function (): void {
    Route::post('telegram', TelegramWebhookController::class)->name('goodman.telegram');
    Route::match(['GET', 'POST'], 'checkout', CheckoutController::class)->name('goodman.checkout');

    Route::prefix('stores/{store}')->whereNumber('store')->middleware(VerifyGoodmanApiToken::class)->group(function (): void {
        Route::get('customers', [StoreDataController::class, 'customers']);
        Route::get('courses', [StoreDataController::class, 'courses']);
        Route::get('orders', [StoreDataController::class, 'orders']);
    });
});
