<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('OWNER','FINANCE','GUDANG','KASIR','DRIVER') NOT NULL DEFAULT 'KASIR'");
    }

    public function down(): void
    {
        DB::table('users')->where('role', 'DRIVER')->update(['role' => 'GUDANG']);
        DB::statement("ALTER TABLE users MODIFY COLUMN role ENUM('OWNER','FINANCE','GUDANG','KASIR') NOT NULL DEFAULT 'KASIR'");
    }
};
