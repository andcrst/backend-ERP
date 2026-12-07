<?php

namespace App\Enums;

/**
 * Status slip gaji (payroll).
 */
enum StatusPayroll: string
{
    case Draft = 'DRAFT';
    case VerifikasiFinance = 'VERIFIKASI_FINANCE';
    case Dibayar = 'DIBAYAR';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draf',
            self::VerifikasiFinance => 'Verifikasi Finance',
            self::Dibayar => 'Dibayar',
        };
    }

    public function sudahDibayar(): bool
    {
        return $this === self::Dibayar;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
