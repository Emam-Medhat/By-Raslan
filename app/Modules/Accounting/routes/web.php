<?php

use App\Modules\Accounting\Http\Controllers\AccountController;
use App\Modules\Accounting\Http\Controllers\ExpenseController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'active', 'nav.access'])->group(function () {
    Route::get('/accounts', [AccountController::class, 'index'])
        ->middleware('perm:acc.view')->name('accounts.index');

    Route::get('/accounts/expenses', [ExpenseController::class, 'index'])
        ->middleware('perm:acc.view')->name('expenses.index');
    Route::post('/accounts/expenses', [ExpenseController::class, 'store'])
        ->middleware('perm:acc.post')->name('expenses.store');
    Route::post('/accounts/expenses/{expense}/decide', [ExpenseController::class, 'decide'])
        ->middleware('perm:acc.approve')->name('expenses.decide');
    Route::post('/accounts/expense-categories', [ExpenseController::class, 'storeCategory'])
        ->middleware('perm:acc.approve')->name('expenses.categories.store');
    Route::put('/accounts/expense-categories/{category}', [ExpenseController::class, 'updateCategory'])
        ->middleware('perm:acc.approve')->name('expenses.categories.update');
    Route::delete('/accounts/expense-categories/{category}', [ExpenseController::class, 'destroyCategory'])
        ->middleware('perm:acc.approve')->name('expenses.categories.destroy');

    Route::get('/accounts/suppliers', [AccountController::class, 'suppliers'])
        ->middleware('perm:acc.view')->name('accounts.suppliers.index');
    Route::get('/accounts/suppliers/{supplier}', [AccountController::class, 'supplier'])
        ->middleware('perm:acc.view')->name('accounts.suppliers.show');
    Route::post('/accounts/suppliers/{supplier}/pay', [AccountController::class, 'paySupplier'])
        ->middleware('perm:acc.pay')->name('accounts.suppliers.pay');
});
