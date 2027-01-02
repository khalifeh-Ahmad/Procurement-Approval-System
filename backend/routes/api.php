<?php

use App\Http\Controllers\AssignmentController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\CurrencyController;
use App\Http\Controllers\DecisionController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\ForwardController;
use App\Http\Controllers\ManagerController;
use App\Http\Controllers\OrderCancellationController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderCorrectionController;
use App\Http\Controllers\OverviewController;
use App\Http\Controllers\PurchaseRequestController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\SupplierController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:login');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [SessionController::class, 'destroy']);
    Route::get('/me', [SessionController::class, 'show']);
    Route::get('/currencies', CurrencyController::class);

    // Reads: every role but Finance; scope and shape are decided by the backend from the user's role.
    Route::middleware('role:EMPLOYEE,PROCUREMENT,MANAGER')->group(function () {
        Route::get('/requests', [PurchaseRequestController::class, 'index']);
        Route::get('/requests/{purchaseRequest}', [PurchaseRequestController::class, 'show']);
    });

    // The staff dashboard: same figures for Procurement and Managers, plus what waits for the caller.
    Route::get('/overview', OverviewController::class)->middleware('role:PROCUREMENT,MANAGER');

    // Only Employees create and change requests (AC0.2). Ownership is enforced by the
    // visibility-scoped {purchaseRequest} binding (404 for anyone else's request).
    Route::middleware('role:EMPLOYEE')->group(function () {
        Route::post('/requests', [PurchaseRequestController::class, 'store']);
        Route::put('/requests/{purchaseRequest}', [PurchaseRequestController::class, 'update']);
        Route::post('/requests/{purchaseRequest}/submit', [PurchaseRequestController::class, 'submit']);
    });

    // Only Procurement maintains suppliers and quotations. Managers see supplier names only
    // through quotation snapshots in the request detail (API contract §8.7).
    Route::middleware('role:PROCUREMENT')->group(function () {
        Route::get('/suppliers', [SupplierController::class, 'index']);
        Route::post('/suppliers', [SupplierController::class, 'store']);
        Route::patch('/suppliers/{supplier}', [SupplierController::class, 'update']);

        // scopeBindings: {quotation} resolves only among {purchaseRequest}'s quotations (404 otherwise).
        Route::scopeBindings()->group(function () {
            Route::post('/requests/{purchaseRequest}/quotations', [QuotationController::class, 'store']);
            Route::patch('/requests/{purchaseRequest}/quotations/{quotation}', [QuotationController::class, 'update']);
            Route::delete('/requests/{purchaseRequest}/quotations/{quotation}', [QuotationController::class, 'destroy']);
        });

        Route::post('/requests/{purchaseRequest}/forward', ForwardController::class);

        // The Managers are chosen when forwarding; afterwards only Procurement may assign or change them.
        Route::get('/managers', ManagerController::class);
        Route::post('/requests/{purchaseRequest}/assignment', AssignmentController::class);

        // Records an order already placed with the supplier; the API places none.
        Route::post('/requests/{purchaseRequest}/order', [OrderController::class, 'store']);

        // The recorded order was never placed: Procurement asks, a Manager confirms or declines (below).
        Route::post('/requests/{purchaseRequest}/order/correction', [OrderCorrectionController::class, 'store']);
        Route::post('/requests/{purchaseRequest}/order/correction/withdraw', [OrderCorrectionController::class, 'withdraw']);

        // It was cancelled with the supplier: Procurement asks, a Manager confirms or declines (below).
        Route::post('/requests/{purchaseRequest}/order/cancellation', [OrderCancellationController::class, 'store']);
        Route::post('/requests/{purchaseRequest}/order/cancellation/withdraw', [OrderCancellationController::class, 'withdraw']);
    });

    // Only Managers decide, and only at an approval level assigned to them (checked under the row
    // lock). Approving level 1 of a two-level request is not final; every other decision is.
    Route::middleware('role:MANAGER')->group(function () {
        Route::post('/requests/{purchaseRequest}/approve', [DecisionController::class, 'approve']);
        Route::post('/requests/{purchaseRequest}/reject', [DecisionController::class, 'reject']);

        // Only the Manager who gave the final approval (checked under the row lock).
        Route::post('/requests/{purchaseRequest}/order/correction/decline', [OrderCorrectionController::class, 'decline']);
        Route::post('/requests/{purchaseRequest}/order/correction/confirm', [OrderCorrectionController::class, 'confirm']);
        Route::post('/requests/{purchaseRequest}/order/cancellation/decline', [OrderCancellationController::class, 'decline']);
        Route::post('/requests/{purchaseRequest}/order/cancellation/confirm', [OrderCancellationController::class, 'confirm']);
    });

    // Only Finance maintains budgets, and it has no request endpoint. Nothing deletes a budget.
    Route::middleware('role:FINANCE')->group(function () {
        Route::get('/departments', DepartmentController::class);
        Route::get('/budgets', [BudgetController::class, 'index']);
        Route::post('/budgets', [BudgetController::class, 'store']);
        Route::get('/budgets/{budget}', [BudgetController::class, 'show']);
        Route::patch('/budgets/{budget}', [BudgetController::class, 'update']);
    });
});

// Which database this process is really on, asked by the browser tests before and after a run
// (frontend/e2e/support/database.ts). Exists only in the testing environment.
if (app()->environment('testing')) {
    Route::get('/testing/database', fn () => (array) DB::selectOne('select database() as `database`, current_user() as account'));
}
