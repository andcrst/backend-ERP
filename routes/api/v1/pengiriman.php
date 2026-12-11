<?php

use App\Http\Controllers\Api\V1\PengirimanController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    // Seluruh siklus pengiriman (ambil, berangkat, POD) dijalankan oleh GUDANG (`warehouse`).
    Route::get('pengiriman', [PengirimanController::class, 'index'])->middleware('role:owner|warehouse|cashier|finance')->name('api.v1.pengiriman.index');
    Route::match(['patch', 'post'], 'pengiriman/{id}/verify', [PengirimanController::class, 'verify'])->middleware('role:finance')->whereNumber('id')->name('api.v1.pengiriman.verify');
    Route::match(['patch', 'post'], 'gudang/pengiriman/{id}/assign', [PengirimanController::class, 'assign'])->middleware('role:owner|finance|warehouse')->whereNumber('id')->name('api.v1.gudang.pengiriman.assign');
    Route::get('driver/pengiriman', [PengirimanController::class, 'driverQueue'])->middleware('role:owner|warehouse')->name('api.v1.driver.pengiriman');
    Route::match(['patch', 'post'], 'driver/pengiriman/{id}/berangkat', [PengirimanController::class, 'berangkat'])->middleware('role:owner|warehouse')->whereNumber('id')->name('api.v1.driver.pengiriman.berangkat');
    Route::post('driver/pengiriman/{id}/pod', [PengirimanController::class, 'pod'])->middleware('role:owner|warehouse')->name('api.v1.driver.pengiriman.pod');
});
