<?php

use App\Http\Controllers\Api\V1\Finance\PayrollController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Modul Payroll & OPEX Gaji Karyawan
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::middleware('role:finance|owner')->prefix('finance/payroll')->group(function (): void {
        Route::get('/karyawan', [PayrollController::class, 'karyawan'])->name('api.v1.finance.payroll.karyawan');
        Route::get('/', [PayrollController::class, 'index'])->name('api.v1.finance.payroll.index');
        Route::get('/preview-insentif', [PayrollController::class, 'previewInsentif'])->name('api.v1.finance.payroll.preview_insentif');
        Route::get('/tarif-insentif', [PayrollController::class, 'getTarifInsentif'])->name('api.v1.finance.payroll.tarif_insentif');
        Route::put('/tarif-insentif', [PayrollController::class, 'updateTarifInsentif'])
            ->middleware('role:finance|owner')
            ->name('api.v1.finance.payroll.tarif_insentif.update');
        Route::post('/generate', [PayrollController::class, 'generate'])->name('api.v1.finance.payroll.generate');
        Route::get('/{payroll}', [PayrollController::class, 'show'])
            ->whereNumber('payroll')
            ->name('api.v1.finance.payroll.show');
        Route::match(['post', 'patch'], '/{payroll}/approve', [PayrollController::class, 'approve'])
            ->middleware('role:owner')
            ->whereNumber('payroll')
            ->name('api.v1.finance.payroll.approve');
        Route::match(['post', 'patch'], '/{payroll}/cairkan', [PayrollController::class, 'bayar'])
            ->middleware('role:finance')
            ->whereNumber('payroll')
            ->name('api.v1.finance.payroll.cairkan');
        Route::post('/{payroll}/bayar', [PayrollController::class, 'bayar'])
            ->middleware('role:finance')
            ->whereNumber('payroll')
            ->name('api.v1.finance.payroll.bayar');
    });

    Route::get('user/payroll/history', [PayrollController::class, 'history'])
        ->name('api.v1.user.payroll.history');
});
