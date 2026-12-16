<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pengeluaran_operasional', function (Blueprint $table): void {
            $table->dateTime('tanggal')->change();
        });
    }

    public function down(): void
    {
        Schema::table('pengeluaran_operasional', function (Blueprint $table): void {
            $table->date('tanggal')->change();
        });
    }
};
