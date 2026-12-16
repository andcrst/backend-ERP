<?php

namespace App\Services;

use App\Enums\AlasanPengeluaran;
use App\Enums\StatusBarang;
use App\Enums\StatusDokumen;
use App\Enums\StatusPayroll;
use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Models\Payroll;
use App\Models\Pengiriman;
use App\Models\Pengeluaran;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Penggajian karyawan & kalkulasi insentif aktivitas gudang.
 */
class PayrollService
{
    public function __construct(
        private readonly NomorDokumenService $nomor,
        private readonly AuditService $audit,
        private readonly PengaturanService $pengaturan,
        private readonly FcmNotificationService $fcm,
    ) {}

    /**
     * Hitung total insentif aktivitas selesai milik petugas gudang untuk periode tertentu.
     */
    public function calculateWarehouseIncentive(int $userId, int $month, int $year): float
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

        $user = User::find($userId);
        if (! $user || strtoupper((string) ($user->role?->value ?? $user->role)) !== 'GUDANG') {
            return [
                'jumlah_pengantaran' => 0,
                'tarif_per_pengantaran' => 0.0,
                'total_insentif' => 0.0,
                'jumlah_trip' => 0,
                'riwayat_delivery' => [],
            ];
        }

        $tarif = max(0.0, (float) (
            $this->pengaturan->ambil('insentif_driver_per_antar')
            ?: $this->pengaturan->ambil('insentif_gudang_per_aktivitas')
            ?? config('erp.payroll.insentif_per_pengiriman', 0)
        ));
        // Hanya hitung pengantaran yang benar-benar dijalankan oleh petugas (`driver_id`)
        // dan sudah diverifikasi Finance agar tidak terjadi insentif ganda via `assigned_by`.
        $deliveries = Pengiriman::query()
            ->where('driver_id', $userId)
            ->where('status', 'DELIVERED')
            ->where('is_verified', true)
            ->whereYear('waktu_selesai', $year)->whereMonth('waktu_selesai', $month)
            ->orderBy('waktu_selesai')->get(['id_pengiriman', 'nomor_pengiriman', 'waktu_selesai', 'insentif_driver']);
        $jumlahPengantaran = $deliveries->count();
        $list = $deliveries->map(fn (Pengiriman $item): array => [
            'nomor_pengiriman' => $item->nomor_pengiriman,
            'waktu_selesai' => $item->waktu_selesai?->toIso8601String(),
            'insentif_driver' => $tarif > 0 ? $tarif : (float) $item->insentif_driver,
        ])->all();
        $total = $tarif > 0
            ? round($jumlahPengantaran * $tarif, 2)
            : round(array_sum(array_column($list, 'insentif_driver')), 2);

        return [
            'jumlah_pengantaran' => $jumlahPengantaran,
            'tarif_per_pengantaran' => $tarif,
            'total_insentif' => $total,
            'jumlah_trip' => $jumlahPengantaran,
            'riwayat_delivery' => $list,
        ];
    }

    /**
     * Buat draf slip gaji bulanan (menghitung insentif pengantaran otomatis & gaji bersih).
     */
    public function generateMonthlyPayroll(
        int $userId,
        int $month,
        int $year,
        float $gajiPokok,
        float $potongan = 0.0,
        ?string $catatan = null,
        ?float $manualInsentif = null,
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

        $user = User::find($userId);
        if (! $user) {
            throw new ApiException('Karyawan tidak ditemukan.', 'NOT_FOUND', 404, [
                'user_id' => ['Karyawan tidak ditemukan.'],
            ]);
        }

        $isGudang = strtoupper((string) ($user->role?->value ?? $user->role)) === 'GUDANG';
        if ($manualInsentif !== null && $manualInsentif < 0) throw new ApiException('Insentif tidak boleh negatif.', 'VALIDATION_ERROR', 422, ['total_insentif' => ['Insentif tidak boleh negatif.']]);
        return DB::transaction(function () use ($userId, $month, $year, $gajiPokok, $potongan, $catatan, $manualInsentif, $isGudang): Payroll {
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

            $totalInsentif = $isGudang
                ? ($manualInsentif ?? $this->calculateWarehouseIncentive($userId, $month, $year))
                : 0.0;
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
                'status' => StatusPayroll::MenungguApprovalOwner->value,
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

            $nomorSlip = $payroll->nomor_slip;
            $slipId = (string) $payroll->id;
            DB::afterCommit(function () use ($nomorSlip, $slipId): void {
                $this->fcm->sendToRole(
                    UserRole::Owner,
                    'Pengajuan Penggajian Baru',
                    "Slip gaji {$nomorSlip} menunggu persetujuan Owner.",
                    [
                        'type' => 'payroll_approval_needed',
                        'reference_id' => $slipId,
                        'target_route' => '/owner/payroll',
                    ],
                );
            });

            return $payroll->load(['user:id,name,email,role', 'diprosesOleh:id,name']);
        });
    }

    /**
     * Approval penggajian tahap 1 oleh Owner -> status DISETUJUI_OWNER + notif ke Finance.
     */
    public function approveByOwner(Payroll $payroll, int $ownerUserId): Payroll
    {
        return DB::transaction(function () use ($payroll, $ownerUserId): Payroll {
            /** @var Payroll $slip */
            $slip = Payroll::query()->with('user:id,name')->lockForUpdate()->findOrFail($payroll->id);

            if (! $slip->status->dapatDisetujuiOwner()) {
                throw new ApiException(
                    'Slip gaji tidak dapat disetujui pada status saat ini.',
                    'VALIDATION_ERROR',
                    422,
                    ['status' => ['Status saat ini: '.$slip->status->value]],
                );
            }

            $sebelum = ['status' => $slip->status->value];

            $slip->forceFill([
                'status' => StatusPayroll::DisetujuiOwner->value,
                'approved_by' => $ownerUserId,
                'approved_at' => now(),
            ])->save();

            $this->audit->catat(
                AuditService::PAYROLL_APPROVE_OWNER,
                $slip,
                $sebelum,
                [
                    'status' => StatusPayroll::DisetujuiOwner->value,
                    'nomor_slip' => $slip->nomor_slip,
                ],
                $ownerUserId,
            );

            $nomorSlip = $slip->nomor_slip;
            $slipId = (string) $slip->id;
            DB::afterCommit(function () use ($nomorSlip, $slipId): void {
                $this->fcm->sendToRole(
                    UserRole::Finance,
                    'Penggajian Disetujui Owner',
                    "Slip gaji {$nomorSlip} telah disetujui Owner dan siap dicairkan.",
                    [
                        'type' => 'payroll_approved',
                        'reference_id' => $slipId,
                        'target_route' => '/finance/payroll',
                    ],
                );
            });

            return $slip->refresh()->load(['user:id,name,email,role', 'diprosesOleh:id,name']);
        });
    }

    /**
     * Bayar/cairkan slip gaji -> status DICAIRKAN + catat OPEX GAJI_KARYAWAN ke pengeluaran & audit_log.
     */
    public function processPayment(Payroll $payroll, int $financeUserId): Payroll
    {
        return DB::transaction(function () use ($payroll, $financeUserId): Payroll {
            /** @var Payroll $slip */
            $slip = Payroll::query()->with('user:id,name')->lockForUpdate()->findOrFail($payroll->id);

            if ($slip->status->sudahDibayar()) {
                throw new ApiException('Slip gaji ini sudah dicairkan.', 'VALIDATION_ERROR', 422, [
                    'status' => ['Slip gaji sudah berstatus '.$slip->status->value.'.'],
                ]);
            }

            if (! $slip->status->dapatDicairkan()) {
                throw new ApiException(
                    'Slip gaji harus disetujui Owner terlebih dahulu sebelum dicairkan.',
                    'VALIDATION_ERROR',
                    422,
                    ['status' => ['Menunggu persetujuan Owner.']],
                );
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
                'status' => StatusPayroll::Dicairkan->value,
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
                    'status' => StatusPayroll::Dicairkan->value,
                    'nomor_slip' => $slip->nomor_slip,
                    'gaji_bersih' => $nominal,
                    'id_pengeluaran' => $pengeluaran->id_pengeluaran,
                    'nomor_pengeluaran' => $pengeluaran->nomor_pengeluaran,
                ],
                $financeUserId,
            );

            $recipientUserId = (int) $slip->user_id;
            $nomorSlip = $slip->nomor_slip;
            $slipId = (string) $slip->id;
            DB::afterCommit(function () use ($recipientUserId, $nomorSlip, $slipId): void {
                $this->fcm->sendToUser(
                    $recipientUserId,
                    'Slip Gaji Dibayar',
                    "Slip gaji {$nomorSlip} telah dibayar oleh Finance.",
                    [
                        'type' => 'payroll_paid',
                        'reference_id' => $slipId,
                        'target_route' => '/finance/payroll-history',
                    ],
                );
            });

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
