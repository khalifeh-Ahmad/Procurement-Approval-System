<?php

use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\PurchaseRequestController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:login');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [SessionController::class, 'destroy']);
    Route::get('/me', [SessionController::class, 'show']);

    // Reads: every role; scope and shape are decided by the backend from the user's role.
    Route::get('/requests', [PurchaseRequestController::class, 'index']);
    Route::get('/requests/{purchaseRequest}', [PurchaseRequestController::class, 'show']);

    // Only Employees create and change requests (AC0.2). Ownership is enforced by the
    // visibility-scoped {purchaseRequest} binding (404 for anyone else's request).
    Route::middleware('role:EMPLOYEE')->group(function () {
        Route::post('/requests', [PurchaseRequestController::class, 'store']);
        Route::put('/requests/{purchaseRequest}', [PurchaseRequestController::class, 'update']);
        Route::post('/requests/{purchaseRequest}/submit', [PurchaseRequestController::class, 'submit']);
    });
});
