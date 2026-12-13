<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pengadaan_item', 'catatan_penerimaan')) {
            Schema::table('pengadaan_item', function (Blueprint $table) {
                $table->text('catatan_penerimaan')->nullable()->after('catatan');
            });
        }

        Schema::table('pengadaan', function (Blueprint $table) {
            if (! Schema::hasColumn('pengadaan', 'catatan_finance')) {
                $table->text('catatan_finance')->nullable()->after('catatan_penolakan');
            }
            if (! Schema::hasColumn('pengadaan', 'status_tindak_lanjut')) {
                $table->string('status_tindak_lanjut', 40)->nullable()->after('catatan_finance');
            }
        });

        // Backfill PO lama yang sudah DITERIMA/SELESAI/DITUTUP agar jumlah_diterima = jumlah_diminta.
        $completedIds = DB::table('pengadaan')
            ->whereIn('status', ['DITERIMA', 'SELESAI', 'DITUTUP'])
            ->pluck('id_pengadaan');

        if ($completedIds->isNotEmpty()) {
            DB::table('pengadaan_item')
                ->whereIn('id_pengadaan', $completedIds)
                ->where('jumlah_diterima', 0)
                ->update(['jumlah_diterima' => DB::raw('jumlah_diminta')]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pengadaan_item', 'catatan_penerimaan')) {
            Schema::table('pengadaan_item', function (Blueprint $table) {
                $table->dropColumn('catatan_penerimaan');
            });
        }

        Schema::table('pengadaan', function (Blueprint $table) {
            $cols = array_values(array_filter([
                Schema::hasColumn('pengadaan', 'catatan_finance') ? 'catatan_finance' : null,
                Schema::hasColumn('pengadaan', 'status_tindak_lanjut') ? 'status_tindak_lanjut' : null,
            ]));
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
