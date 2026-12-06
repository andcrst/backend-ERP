<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-level approval pengadaan: Gudang -> Finance -> Owner -> Gudang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pengadaan', function (Blueprint $table) {
            $table->string('status', 30)->default('DIAJUKAN')->change();

            $table->foreignId('disetujui_finance_oleh')
                ->nullable()
                ->after('id_penyetuju')
                ->constrained('users', 'id')
                ->nullOnDelete();
            $table->timestamp('tanggal_verifikasi_finance')
                ->nullable()
                ->after('disetujui_finance_oleh');
            $table->foreignId('disetujui_owner_oleh')
                ->nullable()
                ->after('tanggal_verifikasi_finance')
                ->constrained('users', 'id')
                ->nullOnDelete();
            $table->timestamp('tanggal_approval_owner')
                ->nullable()
                ->after('disetujui_owner_oleh');
            $table->text('catatan_penolakan')
                ->nullable()
                ->after('catatan_keputusan');
        });
    }

    public function down(): void
    {
        Schema::table('pengadaan', function (Blueprint $table) {
            $table->dropForeign(['disetujui_finance_oleh']);
            $table->dropForeign(['disetujui_owner_oleh']);
            $table->dropColumn([
                'disetujui_finance_oleh',
                'tanggal_verifikasi_finance',
                'disetujui_owner_oleh',
                'tanggal_approval_owner',
                'catatan_penolakan',
            ]);
            $table->string('status', 12)->default('DIAJUKAN')->change();
        });
    }
};
