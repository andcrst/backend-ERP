<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('stok')
            ->whereNull('harga_modal')
            ->where('harga', '>', 0)
            ->update([
                'harga_modal' => DB::raw('ROUND(harga * 0.85)'),
            ]);
    }

    public function down(): void
    {
        // No-op: retain backfilled cost prices.
    }
};
