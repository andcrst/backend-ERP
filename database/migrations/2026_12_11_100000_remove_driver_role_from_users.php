<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Menyatukan peran pengantaran ke GUDANG.
 *
 * Role `DRIVER` dihapus dari ENUM `users.role`; seluruh akun lama yang masih
 * memakai `DRIVER` dipetakan ke `GUDANG` terlebih dahulu agar perubahan ENUM
 * aman dijalankan tanpa error data truncation.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1) Petakan data lama SEBELUM nilai DRIVER dihapus dari ENUM.
        DB::table('users')->where('role', 'DRIVER')->update(['role' => 'GUDANG']);

        // 2) Sisakan hanya peran aktif: OWNER, FINANCE, GUDANG, KASIR.
        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('OWNER','FINANCE','GUDANG','KASIR') NOT NULL DEFAULT 'KASIR'");
    }

    public function down(): void
    {
        // Kembalikan opsi DRIVER agar migrasi dapat di-rollback.
        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('OWNER','FINANCE','GUDANG','KASIR','DRIVER') NOT NULL DEFAULT 'KASIR'");
    }
};
