<?php

use Illuminate\Support\Facades\Route;
use Modules\Gateways\Flutterwave\FlutterwaveController;

Route::middleware(['web', 'auth', '2fa', 'throttle:20,1'])->group(function () {
    Route::post('gateway/flutterwave/test-capture/{invoice}', [FlutterwaveController::class, 'capture'])
        ->name('cowebplus.flutterwave.capture');
    Route::get('gateway/flutterwave/test-return', [FlutterwaveController::class, 'returned'])
        ->name('cowebplus.flutterwave.return');
});
