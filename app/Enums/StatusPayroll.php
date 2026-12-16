<?php

namespace App\Enums;

/**
 * Status slip gaji (payroll).
 */
enum StatusPayroll: string
{
    case MenungguApprovalOwner = 'MENUNGGU_APPROVAL_OWNER';
    case DisetujuiOwner = 'DISETUJUI_OWNER';
    case Dicairkan = 'DICAIRKAN';
    case Draft = 'DRAFT';
    case VerifikasiFinance = 'VERIFIKASI_FINANCE';
    case Dibayar = 'DIBAYAR';

    public function label(): string
    {
        return match ($this) {
            self::MenungguApprovalOwner => 'Menunggu Approval Owner',
            self::DisetujuiOwner => 'Disetujui Owner',
            self::Dicairkan => 'Dicairkan',
            self::Draft => 'Draf',
            self::VerifikasiFinance => 'Verifikasi Finance',
            self::Dibayar => 'Dibayar',
        };
    }

    public function dapatDisetujuiOwner(): bool
    {
        return in_array($this, [
            self::MenungguApprovalOwner,
            self::Draft,
            self::VerifikasiFinance,
        ], true);
    }

    public function dapatDicairkan(): bool
    {
        return $this === self::DisetujuiOwner;
    }

    public function sudahDibayar(): bool
    {
        return $this === self::Dibayar || $this === self::Dicairkan;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
