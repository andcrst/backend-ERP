<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['nomor_pengiriman', 'id_transaksi', 'driver_id', 'assigned_by', 'nama_penerima', 'telepon_penerima', 'alamat_tujuan', 'biaya_angkut', 'insentif_driver', 'status', 'is_verified', 'verified_by', 'verified_at', 'foto_pod', 'ttd_penerima', 'waktu_berangkat', 'waktu_selesai', 'catatan'])]
class Pengiriman extends Model
{
    protected $table = 'pengiriman';
    protected $primaryKey = 'id_pengiriman';

    protected function casts(): array
    {
        return ['biaya_angkut' => 'decimal:2', 'insentif_driver' => 'decimal:2', 'is_verified' => 'boolean', 'waktu_berangkat' => 'datetime', 'waktu_selesai' => 'datetime', 'verified_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $pengiriman): void {
            if (! $pengiriman->nomor_pengiriman) {
                $prefix = 'DLV-'.now()->format('Ymd').'-';
                $last = static::query()->where('nomor_pengiriman', 'like', $prefix.'%')->orderByDesc('nomor_pengiriman')->value('nomor_pengiriman');
                $next = $last && preg_match('/-(\d+)$/', $last, $m) ? (int) $m[1] + 1 : 1;
                $pengiriman->nomor_pengiriman = $prefix.sprintf('%04d', $next);
            }
        });
    }

    public function transaksi(): BelongsTo { return $this->belongsTo(Transaksi::class, 'id_transaksi', 'id_transaksi'); }
    public function driver(): BelongsTo { return $this->belongsTo(User::class, 'driver_id'); }
    public function assignedBy(): BelongsTo { return $this->belongsTo(User::class, 'assigned_by'); }
    public function verifikator(): BelongsTo { return $this->belongsTo(User::class, 'verified_by'); }
}
