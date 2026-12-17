<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BalanceController;
use App\Http\Controllers\ChecklistController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\GroupController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PersonalToolsController;
use App\Http\Controllers\PollController;
use App\Http\Controllers\SettlementController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    // مسارات عامة (بدون توكن)
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);

    // استعادة كلمة المرور (عامة، وحدود الطلبات معرّفة في AppServiceProvider)
    Route::prefix('auth/password')->group(function () {
        Route::post('/forgot', [PasswordResetController::class, 'forgot'])->middleware('throttle:password-forgot');
        Route::post('/verify-code', [PasswordResetController::class, 'verifyCode'])->middleware('throttle:password-verify');
        Route::post('/reset', [PasswordResetController::class, 'reset'])->middleware('throttle:password-reset');
    });

    // مسارات محمية (تحتاج توكن)
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);

        // أدوات شخصية: «دفتر الذمة» و«مصاريف طلعاتي هالشهر»، ونقل بيانات الضيف للحساب
        Route::get('/me/ledger', [PersonalToolsController::class, 'ledgerIndex']);
        Route::post('/me/ledger', [PersonalToolsController::class, 'ledgerStore']);
        Route::patch('/me/ledger/{entry}', [PersonalToolsController::class, 'ledgerUpdate']);
        Route::delete('/me/ledger/{entry}', [PersonalToolsController::class, 'ledgerDestroy']);
        Route::get('/me/outings', [PersonalToolsController::class, 'outingsSummary']);
        Route::post('/me/outings', [PersonalToolsController::class, 'outingsStore']);
        Route::delete('/me/outings/{entry}', [PersonalToolsController::class, 'outingsDestroy']);
        Route::put('/me/budget', [PersonalToolsController::class, 'budgetUpdate']);
        Route::post('/me/sync', [PersonalToolsController::class, 'sync']);

        // المجموعات
        Route::get('/groups', [GroupController::class, 'index']);
        Route::post('/groups', [GroupController::class, 'store']);
        Route::get('/groups/{group}', [GroupController::class, 'show']);
        Route::put('/groups/{group}', [GroupController::class, 'update']);
        Route::delete('/groups/{group}', [GroupController::class, 'destroy']);

        // أعضاء المجموعة
        Route::post('/groups/{group}/members', [GroupController::class, 'addMember']);
        Route::delete('/groups/{group}/members/{user}', [GroupController::class, 'removeMember']);

        // المصاريف
        Route::get('/groups/{group}/expenses', [ExpenseController::class, 'index']);
        Route::post('/groups/{group}/expenses', [ExpenseController::class, 'store']);
        Route::get('/groups/{group}/expenses/{expense}', [ExpenseController::class, 'show']);
        Route::put('/groups/{group}/expenses/{expense}', [ExpenseController::class, 'update']);
        Route::delete('/groups/{group}/expenses/{expense}', [ExpenseController::class, 'destroy']);

        // الأرصدة
        Route::get('/groups/{group}/balances', [BalanceController::class, 'index']);
        Route::get('/groups/{group}/simplify', [BalanceController::class, 'simplify']);

        // التسويات
        Route::get('/groups/{group}/settlements', [SettlementController::class, 'index']);
        Route::post('/groups/{group}/settlements', [SettlementController::class, 'store']);
        Route::delete('/groups/{group}/settlements/{settlement}', [SettlementController::class, 'destroy']);

        // «فكّنا من الحيرة»: تصويت سريع + قرعة
        Route::get('/groups/{group}/polls', [PollController::class, 'index']);
        Route::post('/groups/{group}/polls', [PollController::class, 'store']);
        Route::post('/groups/{group}/polls/{poll}/options', [PollController::class, 'addOption']);
        Route::post('/groups/{group}/polls/{poll}/vote', [PollController::class, 'vote']);
        Route::post('/groups/{group}/polls/{poll}/close', [PollController::class, 'close']);
        Route::post('/groups/{group}/polls/{poll}/draw', [PollController::class, 'draw']);
        Route::post('/groups/{group}/polls/{poll}/expense', [PollController::class, 'expense']);
        Route::delete('/groups/{group}/polls/{poll}', [PollController::class, 'destroy']);

        // «مين بيجيب وش؟»: قائمة الأغراض
        Route::get('/groups/{group}/checklist', [ChecklistController::class, 'index']);
        Route::post('/groups/{group}/checklist', [ChecklistController::class, 'store']);
        Route::post('/groups/{group}/checklist/{item}/claim', [ChecklistController::class, 'claim']);
        Route::delete('/groups/{group}/checklist/{item}/claim', [ChecklistController::class, 'unclaim']);
        Route::post('/groups/{group}/checklist/{item}/expense', [ChecklistController::class, 'expense']);
        Route::delete('/groups/{group}/checklist/{item}', [ChecklistController::class, 'destroy']);
    });

});