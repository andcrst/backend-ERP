<?php

namespace App\Models;

use App\Enums\StatusPayroll;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Slip gaji karyawan / insentif pengantaran driver.
 */
#[Fillable([
    'nomor_slip',
    'user_id',
    'periode_bulan',
    'periode_tahun',
    'gaji_pokok',
    'total_insentif',
    'total_potongan',
    'gaji_bersih',
    'status',
    'tanggal_dibayar',
    'diproses_oleh',
    'approved_by',
    'approved_at',
    'catatan',
])]
class Payroll extends Model
{
    protected $table = 'payrolls';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'periode_bulan' => 'integer',
            'periode_tahun' => 'integer',
            'gaji_pokok' => 'decimal:2',
            'total_insentif' => 'decimal:2',
            'total_potongan' => 'decimal:2',
            'gaji_bersih' => 'decimal:2',
            'status' => StatusPayroll::class,
            'tanggal_dibayar' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function diprosesOleh(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diproses_oleh', 'id');
    }
}
