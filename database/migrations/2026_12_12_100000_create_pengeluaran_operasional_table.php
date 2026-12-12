<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pengeluaran_operasional', function (Blueprint $table): void {
            $table->id();
            $table->date('tanggal');
            $table->string('kategori', 50);
            $table->string('deskripsi', 200);
            $table->text('keterangan')->nullable();
            $table->decimal('nominal', 15, 2);
            $table->string('metode_pembayaran', 30)->default('TUNAI');
            $table->foreignId('dicatat_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('tanggal');
            $table->index('kategori');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pengeluaran_operasional');
    }
};
