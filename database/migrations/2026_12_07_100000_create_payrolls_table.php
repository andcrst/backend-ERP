<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payrolls', function (Blueprint $table) {
            $table->id();
            $table->string('nomor_slip', 30)->unique();
            $table->foreignId('user_id')->constrained('users', 'id')->restrictOnDelete();
            $table->integer('periode_bulan');
            $table->integer('periode_tahun');
            $table->decimal('gaji_pokok', 15, 2);
            $table->decimal('total_insentif', 15, 2)->default(0);
            $table->decimal('total_potongan', 15, 2)->default(0);
            $table->decimal('gaji_bersih', 15, 2);
            $table->enum('status', ['DRAFT', 'VERIFIKASI_FINANCE', 'DIBAYAR'])->default('DRAFT');
            $table->timestamp('tanggal_dibayar')->nullable();
            $table->foreignId('diproses_oleh')->nullable()->constrained('users', 'id')->nullOnDelete();
            $table->text('catatan')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'periode_bulan', 'periode_tahun'], 'payrolls_user_periode_unique');
            $table->index(['periode_tahun', 'periode_bulan', 'status'], 'payrolls_periode_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payrolls');
    }
};
