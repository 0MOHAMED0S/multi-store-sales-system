<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\PieceController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\TreasuryController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function (): void {
    Route::post('/login', [AuthController::class, 'login'])->name('api.auth.login');

    Route::middleware(['auth:api', 'store.employee'])->group(function (): void {
        Route::get('/me', [AuthController::class, 'me'])->name('api.auth.me');
        Route::post('/logout', [AuthController::class, 'logout'])->name('api.auth.logout');
    });
});

Route::middleware(['auth:api', 'store.employee'])->group(function (): void {
    Route::post('/sales', [SaleController::class, 'store'])
        ->middleware('idempotency')
        ->name('api.sales.store');

    Route::get('/invoices', [InvoiceController::class, 'index'])->name('api.invoices.index');
    Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->name('api.invoices.show');

    Route::get('/pieces', [PieceController::class, 'index'])->name('api.pieces.index');
    Route::get('/pieces/{code}', [PieceController::class, 'show'])->name('api.pieces.show');

    Route::get('/treasury', [TreasuryController::class, 'show'])->name('api.treasury.show');
    Route::get('/treasury/movements', [TreasuryController::class, 'movements'])->name('api.treasury.movements');
    Route::patch('/treasury/status', [TreasuryController::class, 'updateStatus'])->name('api.treasury.status');
});
