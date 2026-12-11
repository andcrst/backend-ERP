<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE transaksi MODIFY COLUMN jenis_pembayaran ENUM('TUNAI', 'QRIS', 'TRANSFER', 'TEMPO') NOT NULL");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE transaksi MODIFY COLUMN jenis_pembayaran ENUM('TUNAI', 'QRIS', 'TRANSFER') NOT NULL");
        }
    }
};
