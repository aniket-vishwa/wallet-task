<?php

use App\Http\Controllers\WalletController;
use App\Http\Middleware\ApiTokenAuth;
use Illuminate\Support\Facades\Route;

Route::post('/register', [WalletController::class, 'register']);

Route::middleware(ApiTokenAuth::class)->prefix('wallet')->group(function () {
    Route::get('/', [WalletController::class, 'show']);
    Route::post('/deposit', [WalletController::class, 'deposit']);
    Route::post('/transfer', [WalletController::class, 'transfer']);
    Route::get('/history', [WalletController::class, 'history']);
});
