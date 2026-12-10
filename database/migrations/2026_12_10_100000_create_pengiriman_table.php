<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pengiriman', function (Blueprint $table): void {
            $table->bigIncrements('id_pengiriman');
            $table->string('nomor_pengiriman', 30)->unique();
            $table->foreignId('id_transaksi')->constrained('transaksi', 'id_transaksi')->cascadeOnDelete();
            $table->foreignId('driver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('nama_penerima', 100);
            $table->string('telepon_penerima', 20)->nullable();
            $table->text('alamat_tujuan');
            $table->decimal('biaya_angkut', 15, 2)->default(0);
            $table->decimal('insentif_driver', 15, 2)->default(0);
            $table->enum('status', ['MENUNGGU_KURIR', 'DALAM_PERJALANAN', 'DELIVERED', 'GAGAL'])->default('MENUNGGU_KURIR');
            $table->string('foto_pod', 255)->nullable();
            $table->string('ttd_penerima', 255)->nullable();
            $table->timestamp('waktu_berangkat')->nullable();
            $table->timestamp('waktu_selesai')->nullable();
            $table->text('catatan')->nullable();
            $table->timestamps();
            $table->index(['driver_id', 'status']);
            $table->index('waktu_selesai');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pengiriman');
    }
};
