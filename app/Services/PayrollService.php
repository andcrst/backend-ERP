<?php

namespace App\Services;

use App\Enums\AlasanPengeluaran;
use App\Enums\StatusBarang;
use App\Enums\StatusDokumen;
use App\Enums\StatusPayroll;
use App\Exceptions\ApiException;
use App\Models\Payroll;
use App\Models\Pengeluaran;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Penggajian karyawan & kalkulasi insentif pengantaran driver.
 */
class PayrollService
{
    public function __construct(
        private readonly NomorDokumenService $nomor,
        private readonly AuditService $audit,
        private readonly PengaturanService $pengaturan,
    ) {}

    /**
     * Hitung total komisi driver dari konfirmasi `SUDAH_DIANTAR` pada bulan/tahun tertentu.
     */
    public function calculateDriverIncentive(int $userId, int $month, int $year): float
    {
        return (float) $this->rincianInsentif($userId, $month, $year)['total_insentif'];
    }

    /**
     * Rincian komponen komisi pengantaran untuk detail slip gaji.
     *
     * @return array{jumlah_pengantaran:int, tarif_per_pengantaran:float, total_insentif:float}
     */
    public function rincianInsentif(int $userId, int $month, int $year): array
    {
        $this->pastikanPeriodeValid($month, $year);

        $mulai = Carbon::create($year, $month, 1)->startOfMonth();
        $selesai = $mulai->copy()->endOfMonth();

        $jumlahPengantaran = (int) DB::table('audit_log')
            ->join('detail_transaksi', 'detail_transaksi.id_detail', '=', 'audit_log.entitas_id')
            ->join('transaksi', 'transaksi.id_transaksi', '=', 'detail_transaksi.id_transaksi')
            ->whereNull('transaksi.deleted_at')
            ->where('audit_log.id_pengguna', $userId)
            ->where('audit_log.aksi', AuditService::BARANG_STATUS_UBAH)
            ->where('audit_log.entitas_tipe', 'detail_transaksi')
            ->whereBetween('audit_log.created_at', [$mulai, $selesai])
            ->where('audit_log.data_sesudah->status_barang', StatusBarang::SudahDiantar->value)
            ->distinct('audit_log.entitas_id')
            ->count('audit_log.entitas_id');

        $tarif = max(0.0, (float) ($this->pengaturan->ambil('insentif_driver_per_antar') ?? 0));

        return [
            'jumlah_pengantaran' => $jumlahPengantaran,
            'tarif_per_pengantaran' => $tarif,
            'total_insentif' => round($jumlahPengantaran * $tarif, 2),
        ];
    }

    /**
     * Buat draf slip gaji bulanan (menghitung insentif driver otomatis & gaji bersih).
     */
    public function generateMonthlyPayroll(
        int $userId,
        int $month,
        int $year,
        float $gajiPokok,
        float $potongan = 0.0,
        ?string $catatan = null,
    ): Payroll {
        $this->pastikanPeriodeValid($month, $year);

        if ($gajiPokok < 0) {
            throw new ApiException('Gaji pokok tidak boleh negatif.', 'VALIDATION_ERROR', 422, [
                'gaji_pokok' => ['Gaji pokok tidak boleh negatif.'],
            ]);
        }

        if ($potongan < 0) {
            throw new ApiException('Total potongan tidak boleh negatif.', 'VALIDATION_ERROR', 422, [
                'total_potongan' => ['Total potongan tidak boleh negatif.'],
            ]);
        }

        if (! User::query()->whereKey($userId)->exists()) {
            throw new ApiException('Karyawan tidak ditemukan.', 'NOT_FOUND', 404, [
                'user_id' => ['Karyawan tidak ditemukan.'],
            ]);
        }

        return DB::transaction(function () use ($userId, $month, $year, $gajiPokok, $potongan, $catatan): Payroll {
            $sudahAda = Payroll::query()
                ->where('user_id', $userId)
                ->where('periode_bulan', $month)
                ->where('periode_tahun', $year)
                ->lockForUpdate()
                ->exists();

            if ($sudahAda) {
                throw new ApiException(
                    'Slip gaji untuk karyawan dan periode ini sudah ada.',
                    'VALIDATION_ERROR',
                    422,
                    ['periode_bulan' => ['Slip gaji periode ini sudah dibuat.']],
                );
            }

            $totalInsentif = $this->calculateDriverIncentive($userId, $month, $year);
            $gajiBersih = round($gajiPokok + $totalInsentif - $potongan, 2);

            if ($gajiBersih < 0) {
                throw new ApiException(
                    'Total potongan tidak boleh melebihi total gaji pokok dan insentif.',
                    'VALIDATION_ERROR',
                    422,
                    ['total_potongan' => ['Potongan melebihi total gaji dan insentif.']],
                );
            }

            $payroll = Payroll::create([
                'nomor_slip' => $this->generateNomorSlip($month, $year),
                'user_id' => $userId,
                'periode_bulan' => $month,
                'periode_tahun' => $year,
                'gaji_pokok' => round($gajiPokok, 2),
                'total_insentif' => $totalInsentif,
                'total_potongan' => round($potongan, 2),
                'gaji_bersih' => $gajiBersih,
                'status' => StatusPayroll::Draft->value,
                'catatan' => $catatan,
            ]);

            $this->audit->catat(
                AuditService::PAYROLL_GENERATE,
                $payroll,
                null,
                [
                    'nomor_slip' => $payroll->nomor_slip,
                    'user_id' => $userId,
                    'periode' => sprintf('%02d/%04d', $month, $year),
                    'gaji_bersih' => (float) $payroll->gaji_bersih,
                ],
                auth()->id(),
            );

            return $payroll->load(['user:id,name,email,role', 'diprosesOleh:id,name']);
        });
    }

    /**
     * Bayar slip gaji -> status DIBAYAR + catat OPEX GAJI_KARYAWAN ke pengeluaran & audit_log.
     */
    public function processPayment(Payroll $payroll, int $financeUserId): Payroll
    {
        return DB::transaction(function () use ($payroll, $financeUserId): Payroll {
            /** @var Payroll $slip */
            $slip = Payroll::query()->with('user:id,name')->lockForUpdate()->findOrFail($payroll->id);

            if ($slip->status->sudahDibayar()) {
                throw new ApiException('Slip gaji ini sudah dibayar.', 'VALIDATION_ERROR', 422, [
                    'status' => ['Slip gaji sudah berstatus DIBAYAR.'],
                ]);
            }

            $nominal = round((float) $slip->gaji_bersih, 2);

            if ($nominal < 0) {
                throw new ApiException('Gaji bersih tidak boleh bernilai negatif.', 'VALIDATION_ERROR', 422, [
                    'gaji_bersih' => ['Gaji bersih tidak valid.'],
                ]);
            }

            $sebelum = ['status' => $slip->status->value];
            $waktu = now();

            $slip->forceFill([
                'status' => StatusPayroll::Dibayar->value,
                'tanggal_dibayar' => $waktu,
                'diproses_oleh' => $financeUserId,
            ])->save();

            $pengeluaran = Pengeluaran::create([
                'nomor_pengeluaran' => $this->nomor->barangKeluar(),
                'tanggal_pengeluaran' => $waktu->toDateString(),
                'alasan' => AlasanPengeluaran::GajiKaryawan->value,
                'id_pengguna' => $financeUserId,
                'status' => StatusDokumen::Posted->value,
                'total_nilai' => $nominal,
                'catatan' => sprintf(
                    'Pembayaran gaji %s (%s) periode %02d/%04d - Rp %s',
                    $slip->nomor_slip,
                    $slip->user?->name ?? 'User #'.$slip->user_id,
                    $slip->periode_bulan,
                    $slip->periode_tahun,
                    number_format($nominal, 0, ',', '.'),
                ),
                'posted_at' => $waktu,
            ]);

            $this->audit->catat(
                AuditService::PAYROLL_BAYAR,
                $slip,
                $sebelum,
                [
                    'status' => StatusPayroll::Dibayar->value,
                    'nomor_slip' => $slip->nomor_slip,
                    'gaji_bersih' => $nominal,
                    'id_pengeluaran' => $pengeluaran->id_pengeluaran,
                    'nomor_pengeluaran' => $pengeluaran->nomor_pengeluaran,
                ],
                $financeUserId,
            );

            return $slip->refresh()->load(['user:id,name,email,role', 'diprosesOleh:id,name']);
        });
    }

    private function generateNomorSlip(int $month, int $year): string
    {
        $prefix = sprintf('PAY-%04d%02d-', $year, $month);

        $maks = DB::table('payrolls')
            ->where('nomor_slip', 'like', $prefix.'%')
            ->lockForUpdate()
            ->pluck('nomor_slip')
            ->reduce(function (int $carry, string $nomor): int {
                return preg_match('/-(\d+)$/', $nomor, $m) === 1
                    ? max($carry, (int) $m[1])
                    : $carry;
            }, 0);

        return sprintf('%s%04d', $prefix, $maks + 1);
    }

    private function pastikanPeriodeValid(int $month, int $year): void
    {
        if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
            throw new ApiException('Periode bulan atau tahun tidak valid.', 'VALIDATION_ERROR', 422, [
                'periode_bulan' => ['Periode bulan harus 1-12 dan tahun 2000-2100.'],
            ]);
        }
    }
}
