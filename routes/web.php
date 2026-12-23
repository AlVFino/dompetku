<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SavingsController;
use App\Http\Controllers\TransactionController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check() ? redirect()->route('dashboard') : redirect()->route('login');
});

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.store');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->name('register.store');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/savings', [SavingsController::class, 'index'])->name('savings.index');
    Route::post('/savings/categories', [SavingsController::class, 'storeCategory'])->name('savings.categories.store');
    Route::put('/savings/categories/{category}', [SavingsController::class, 'updateCategory'])->name('savings.categories.update');
    Route::delete('/savings/categories/{category}', [SavingsController::class, 'destroyCategory'])->name('savings.categories.destroy');
    Route::post('/savings/categories/{category}/complete', [SavingsController::class, 'completeCategory'])->name('savings.categories.complete');
    Route::post('/savings/top-up', [SavingsController::class, 'topUp'])->name('savings.top-up');
    Route::post('/savings/categories/{category}/allocate', [SavingsController::class, 'allocate'])->name('savings.categories.allocate');
    Route::post('/savings/spend', [SavingsController::class, 'spend'])->name('savings.spend');
    Route::put('/balance', [DashboardController::class, 'updateBalance'])->name('balance.update');
    Route::post('/budget/reset', [DashboardController::class, 'resetBudget'])->name('budget.reset');
    Route::put('/balance/allocations', [DashboardController::class, 'updateOpeningAllocations'])->name('balance.allocations.update');
    Route::post('/budget/sweep', [DashboardController::class, 'sweep'])->name('budget.sweep');

    Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions.index');
    Route::get('/transactions/create', [TransactionController::class, 'create'])->name('transactions.create');
    Route::post('/transactions', [TransactionController::class, 'store'])->name('transactions.store');
    Route::delete('/transactions/{transaction}', [TransactionController::class, 'destroy'])->name('transactions.destroy');
    Route::get('/transactions/export', [TransactionController::class, 'export'])->name('transactions.export');

    Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
    Route::put('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');

    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
});
