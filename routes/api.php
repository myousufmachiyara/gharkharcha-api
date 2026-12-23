<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillController;
use App\Http\Controllers\Api\BudgetController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\HouseholdController;
use App\Http\Controllers\Api\IncomeController;
use App\Http\Controllers\Api\LoanController;
use App\Http\Controllers\Api\MemberController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PlannerController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SavingsController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\ZakatController;
use App\Http\Middleware\EnsureHouseholdMember;
use Illuminate\Support\Facades\Route;

/*
| GharKharcha API · Version 1
| All routes are under /api. Send "Accept: application/json".
*/

Route::get('/health', fn () => ['status' => 'ok']);

// Sign in with a 6-digit code
Route::prefix('auth')->middleware('throttle:20,1')->group(function () {
    Route::post('/request-code', [AuthController::class, 'requestCode']);
    Route::post('/verify-code', [AuthController::class, 'verifyCode']);
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Delete my account (works with or without a household)
    Route::delete('/account', [SettingsController::class, 'destroy']);

    // Onboarding: create the household (once per user in V1)
    Route::post('/households', [HouseholdController::class, 'store']);

    // Everything below needs a household and only sees that household's data
    Route::middleware(EnsureHouseholdMember::class)->group(function () {
        Route::get('/household', [HouseholdController::class, 'show']);
        Route::get('/categories', [CategoryController::class, 'index']);
        Route::get('/budget', [BudgetController::class, 'index']);
        Route::put('/budget', [BudgetController::class, 'update']);

        // Home screen numbers
        Route::get('/dashboard', DashboardController::class);

        // Kharcha: expenses
        Route::get('/expenses', [ExpenseController::class, 'index']);
        Route::post('/expenses', [ExpenseController::class, 'store']);
        Route::put('/expenses/{id}', [ExpenseController::class, 'update']);
        Route::delete('/expenses/{id}', [ExpenseController::class, 'destroy']);

        // Income
        Route::get('/income', [IncomeController::class, 'index']);
        Route::post('/income-sources', [IncomeController::class, 'storeSource']);
        Route::put('/income-sources/{id}', [IncomeController::class, 'updateSource']);
        Route::delete('/income-sources/{id}', [IncomeController::class, 'destroySource']);
        Route::post('/income-sources/{id}/received', [IncomeController::class, 'markReceived']);
        Route::post('/income-entries', [IncomeController::class, 'storeEntry']);
        Route::delete('/income-entries/{id}', [IncomeController::class, 'destroyEntry']);

        // Udhaar, qist and loans
        Route::get('/loans', [LoanController::class, 'index']);
        Route::post('/loans', [LoanController::class, 'store']);
        Route::put('/loans/{id}', [LoanController::class, 'update']);
        Route::delete('/loans/{id}', [LoanController::class, 'destroy']);
        Route::post('/loans/{id}/payments', [LoanController::class, 'pay']);

        // Bachat: savings goals and committees
        Route::get('/bachat', [SavingsController::class, 'index']);
        Route::post('/goals', [SavingsController::class, 'storeGoal']);
        Route::put('/goals/{id}', [SavingsController::class, 'updateGoal']);
        Route::delete('/goals/{id}', [SavingsController::class, 'destroyGoal']);
        Route::post('/goals/{id}/contributions', [SavingsController::class, 'contribute']);
        Route::post('/committees', [SavingsController::class, 'storeCommittee']);
        Route::put('/committees/{id}', [SavingsController::class, 'updateCommittee']);
        Route::delete('/committees/{id}', [SavingsController::class, 'destroyCommittee']);
        Route::post('/committees/{id}/payments', [SavingsController::class, 'payCommittee']);
        Route::delete('/committees/{id}/payments/{month}', [SavingsController::class, 'unpayCommittee']);

        // Yearly planner
        Route::get('/planner', [PlannerController::class, 'index']);
        Route::post('/yearly-costs', [PlannerController::class, 'store']);
        Route::put('/yearly-costs/{id}', [PlannerController::class, 'update']);
        Route::delete('/yearly-costs/{id}', [PlannerController::class, 'destroy']);
        Route::post('/yearly-costs/{id}/save', [PlannerController::class, 'save']);

        // Zakat
        Route::get('/zakat', [ZakatController::class, 'show']);
        Route::put('/zakat', [ZakatController::class, 'update']);
        Route::post('/zakat/payments', [ZakatController::class, 'pay']);
        Route::delete('/zakat/payments/{id}', [ZakatController::class, 'deletePayment']);

        // Saved utility bills
        Route::get('/bills', [BillController::class, 'index']);
        Route::post('/bills', [BillController::class, 'store']);
        Route::put('/bills/{id}', [BillController::class, 'update']);
        Route::delete('/bills/{id}', [BillController::class, 'destroy']);
        Route::post('/bills/{id}/pay', [BillController::class, 'pay']);
        Route::delete('/bills/{id}/payments/{month}', [BillController::class, 'unpay']);

        // Monthly report and notifications
        Route::get('/report', [ReportController::class, 'show']);
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
        Route::post('/notifications/{id}/read', [NotificationController::class, 'read']);

        // Settings and my data
        Route::get('/settings', [SettingsController::class, 'show']);
        Route::put('/settings', [SettingsController::class, 'update']);
        Route::post('/account/export', [SettingsController::class, 'export']);

        // People in the household
        Route::get('/members', [MemberController::class, 'index']);
    });
});
