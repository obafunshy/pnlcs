<?php

use Illuminate\Support\Facades\Route;
use Modules\Gateways\Flutterwave\FlutterwaveController;
use Modules\Gateways\Flutterwave\FlutterwaveReviewController;

Route::middleware(['web', 'auth', '2fa', 'throttle:20,1'])->group(function () {
    Route::post('gateway/flutterwave/test-capture/{invoice}', [FlutterwaveController::class, 'capture'])
        ->name('cowebplus.flutterwave.capture');
    Route::get('gateway/flutterwave/test-return', [FlutterwaveController::class, 'returned'])
        ->name('cowebplus.flutterwave.return');
    Route::post('gateway/flutterwave/live-capture/{invoice}', [FlutterwaveController::class, 'capture'])
        ->name('cowebplus.flutterwave.live.capture');
    Route::get('gateway/flutterwave/live-return', [FlutterwaveController::class, 'returned'])
        ->name('cowebplus.flutterwave.live.return');
});


Route::middleware(['web', 'admin.auth', 'admin.2fa', 'admin.permission:manage_gateways', 'throttle:60,1'])
    ->get('admin/config/flutterwave/reviews', FlutterwaveReviewController::class)
    ->name('cowebplus.flutterwave.reviews');
