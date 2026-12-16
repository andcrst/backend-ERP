<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PengeluaranOperasional extends Model
{
    protected $table = 'pengeluaran_operasional';

    protected $fillable = [
        'tanggal',
        'kategori',
        'deskripsi',
        'keterangan',
        'nominal',
        'metode_pembayaran',
        'dicatat_oleh',
    ];

    protected function casts(): array
    {
        return [
            'tanggal' => 'datetime',
            'nominal' => 'float',
        ];
    }

    public function pencatat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dicatat_oleh');
    }
}
