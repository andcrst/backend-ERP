<?php

use App\Http\Controllers\Api\V1\PengirimanController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::get('pengiriman', [PengirimanController::class, 'index'])->middleware('role:owner|warehouse|cashier|finance')->name('api.v1.pengiriman.index');
    Route::match(['patch', 'post'], 'gudang/pengiriman/{id}/assign', [PengirimanController::class, 'assign'])->middleware('role:owner|warehouse')->whereNumber('id')->name('api.v1.gudang.pengiriman.assign');
    Route::get('driver/pengiriman', [PengirimanController::class, 'driverQueue'])->middleware('role:driver')->name('api.v1.driver.pengiriman');
    Route::match(['patch', 'post'], 'driver/pengiriman/{id}/berangkat', [PengirimanController::class, 'berangkat'])->middleware('role:driver')->whereNumber('id')->name('api.v1.driver.pengiriman.berangkat');
    Route::post('driver/pengiriman/{id}/pod', [PengirimanController::class, 'pod'])->middleware('role:driver')->whereNumber('id')->name('api.v1.driver.pengiriman.pod');
});
