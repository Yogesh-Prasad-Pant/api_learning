
<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Payment\EsewaPaymentController;
use App\Http\Controllers\Payment\KhaltiPaymentController;

Route::middleware(['auth:sanctum', 'customer.only'])->group(function () {
    Route::post('/esewa/initiate', [EsewaPaymentController::class, 'initiate']);
    Route::post('/khalti/initiate', [KhaltiPaymentController::class, 'initiate']);
});

// Gateway callbacks must remain public.
Route::get('/esewa/success', [EsewaPaymentController::class, 'success']);
Route::get('/esewa/failure', [EsewaPaymentController::class, 'failure']);
Route::get('/khalti/return', [KhaltiPaymentController::class, 'callback']);
