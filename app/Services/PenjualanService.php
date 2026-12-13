<?php

namespace App\Services;

use App\Enums\JenisMutasiStok;
use App\Enums\JenisPembayaran;
use App\Enums\StatusBarang;
use App\Enums\StatusPembayaran;
use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Models\DetailTransaksi;
use App\Models\Pelanggan;
use App\Models\Pengiriman;
use App\Models\Stok;
use App\Models\Transaksi;
use Illuminate\Support\Facades\DB;

/**
 * Inti alur kasir (CP-1).
 *
 * Aturan kunci:
 * - Harga SELALU dari database; snapshot disalin ke baris (B9/AR4).
 * - Stok dipotong HANYA untuk barang berstatus `DIAMBIL` (B1/B2).
 * - `MENUNGGU_DIANTAR` belum menyentuh stok; stok berkurang saat gudang
 *   mengonfirmasi `SUDAH_DIANTAR` (lihat ubahStatusBarang).
 * - `total_pembayaran` = subtotal seluruh barang + `biaya_angkut` pengiriman.
 */
class PenjualanService
{
    public function __construct(
        private readonly StokMutasiService $mutasi,
        private readonly NomorDokumenService $nomor,
        private readonly AuditService $audit,
        private readonly FcmNotificationService $fcm,
    ) {}

    /**
     * Buat transaksi penjualan.
     *
     * @param  array{
     *     detail: list<array{id_produk:int, jumlah:int, status_barang?:string}>,
     *     jenis_pembayaran: string,
     *     jumlah_bayar?: float|int|string|null,
     *     referensi_pembayaran?: string|null,
     *     id_pelanggan?: int|null,
     *     requires_delivery?: bool,
     *     biaya_angkut?: int|float|string|null,
     *     nama_penerima?: string|null,
     *     telepon_penerima?: string|null,
     *     alamat_tujuan?: string|null,
     *     catatan?: string|null
     * }  $data
     */
    public function buat(array $data, ?int $idPengguna = null): Transaksi
    {
        $jenis = JenisPembayaran::from($data['jenis_pembayaran']);
        $idPelanggan = $data['id_pelanggan'] ?? null;

        return DB::transaction(function () use ($data, $jenis, $idPelanggan, $idPengguna): Transaksi {
            $pelanggan = $this->cariPelanggan($idPelanggan);

            // Urutkan id produk agar penguncian baris konsisten (bebas deadlock).
            $ids = collect($data['detail'])->pluck('id_produk')->sort()->values()->all();

            /** @var array<int, Stok> $stok */
            $stok = Stok::query()
                ->whereIn('id_produk', $ids)
                ->lockForUpdate()
                ->get()
                ->keyBy('id_produk')
                ->all();

            $subtotalBarang = 0;
            $baris = [];
            $potong = [];
            $pesan = [];

            foreach ($data['detail'] as $item) {
                $produk = $stok[$item['id_produk']] ?? null;

                if ($produk === null) {
                    throw new ApiException('Produk tidak ditemukan pada tabel stok.', 'NOT_FOUND', 404);
                }

                $jumlah = (int) $item['jumlah'];
                $status = isset($item['status_barang'])
                    ? StatusBarang::from($item['status_barang'])
                    : StatusBarang::Diambil;

                $subTotal = $jumlah * (int) $produk->harga;

                $subtotalBarang += $subTotal;

                $baris[] = [
                    'id_produk' => $produk->id_produk,
                    'jumlah' => $jumlah,
                    'status_barang' => $status->value,
                    'harga_satuan' => (int) $produk->harga,
                    'nama_produk_snapshot' => $produk->nama_produk,
                    'harga_modal_snapshot' => $produk->harga_modal,
                    'sub_total' => $subTotal,
                ];

                // Barang DIAMBIL langsung memotong stok; MENUNGGU_DIANTAR mereservasi stok.
                if ($status === StatusBarang::Diambil) {
                    $potong[] = ['produk' => $produk, 'jumlah' => $jumlah];
                } elseif ($status === StatusBarang::MenungguDiantar) {
                    $pesan[] = ['produk' => $produk, 'jumlah' => $jumlah];
                }
            }

            $this->pastikanTujuanPengantaran($baris, $pelanggan);

            // Stok tersedia diperiksa LEBIH DULU untuk barang diambil maupun diantar.
            foreach (array_merge($potong, $pesan) as $satu) {
                $this->mutasi->pastikanCukup($satu['produk'], $satu['jumlah']);
            }

            $biayaPengiriman = $this->hitungBiayaPengiriman($data, $baris);
            $totalPembayaran = $subtotalBarang + $biayaPengiriman;

            [$statusBayar, $kembalian] = $this->hitungPembayaran($jenis, $totalPembayaran, $data['jumlah_bayar'] ?? null);

            $transaksi = Transaksi::create([
                'nomor_struk' => $this->nomor->struk(),
                'id_pengguna' => $idPengguna ?? auth()->id(),
                'id_pelanggan' => $pelanggan?->id_pelanggan,
                'tanggal_transaksi' => now(),
                'total_pembayaran' => $totalPembayaran,
                'jenis_pembayaran' => $jenis->value,
                'status_pembayaran' => $statusBayar->value,
                'jumlah_bayar' => $jenis === JenisPembayaran::Tunai && ($data['jumlah_bayar'] ?? null) !== null
                    ? (float) $data['jumlah_bayar']
                    : null,
                'referensi_pembayaran' => $data['referensi_pembayaran'] ?? null,
                'kembalian' => $kembalian,
                'biaya_angkut' => $biayaPengiriman,
                'catatan' => $data['catatan'] ?? null,
            ]);

            foreach ($baris as $satu) {
                DetailTransaksi::create($satu + ['id_transaksi' => $transaksi->id_transaksi]);
            }

            $perluKirim = $biayaPengiriman > 0
                || (bool) ($data['requires_delivery'] ?? false)
                || collect($baris)->contains(fn (array $item): bool => $item['status_barang'] === StatusBarang::MenungguDiantar->value);
            if ($perluKirim) {
                $nama = $data['nama_penerima'] ?? $pelanggan?->nama_pelanggan;
                $alamat = $data['alamat_tujuan'] ?? $pelanggan?->alamat;
                if (! is_string($nama) || trim($nama) === '' || ! is_string($alamat) || trim($alamat) === '') {
                    throw new ApiException('Nama penerima dan alamat tujuan wajib untuk pengiriman.', 'ALAMAT_WAJIB', 422, [
                        'nama_penerima' => ['Nama penerima wajib diisi.'], 'alamat_tujuan' => ['Alamat tujuan wajib diisi.'],
                    ]);
                }
                $insentif = max(0, (float) app(PengaturanService::class)->ambil('insentif_driver_per_antar'));
                $transaksi->pengiriman()->create([
                    'nama_penerima' => $nama,
                    'telepon_penerima' => $data['telepon_penerima'] ?? $pelanggan?->telepon,
                    'alamat_tujuan' => $alamat,
                    'biaya_angkut' => $biayaPengiriman,
                    'insentif_driver' => $insentif,
                    'status' => 'MENUNGGU_KURIR',
                ]);
            }

            $this->potongStok($potong, $transaksi, $idPengguna);
            $this->reservasiStok($pesan);

            $this->audit->catat(
                AuditService::SALE_CREATE,
                $transaksi,
                null,
                [
                    'nomor_struk' => $transaksi->nomor_struk,
                    'total_pembayaran' => (float) $transaksi->total_pembayaran,
                    'barang_diambil' => count(array_filter($baris, fn (array $b): bool => $b['status_barang'] === StatusBarang::Diambil->value)),
                    'barang_diantar' => count(array_filter($baris, fn (array $b): bool => $b['status_barang'] === StatusBarang::MenungguDiantar->value)),
                ],
                $idPengguna,
            );

            if ($perluKirim) {
                $nomorStruk = $transaksi->nomor_struk;
                $idTransaksi = (string) $transaksi->id_transaksi;
                DB::afterCommit(function () use ($nomorStruk, $idTransaksi): void {
                    $this->fcm->sendToRole(
                        UserRole::Gudang,
                        'Pesanan Antar Baru',
                        "Transaksi {$nomorStruk} menunggu pengantaran.",
                        [
                            'type' => 'delivery_order',
                            'reference_id' => $idTransaksi,
                            'target_route' => '/scm/deliveries',
                        ],
                    );
                });
            }

            return $transaksi->load('detail.produk', 'pengguna', 'pelanggan', 'pengiriman');
        });
    }

    /**
     * Ubah status satu barang (oleh Petugas Gudang).
     *
     * - `SUDAH_DIANTAR`: memotong stok saat itu juga (B4).
     * - `GAGAL_DIANTAR`: stok TIDAK berubah (B5).
     * - Biaya angkut wajib terisi lebih dulu (B7).
     */
    public function ubahStatusBarang(
        Transaksi $transaksi,
        DetailTransaksi $baris,
        StatusBarang $tujuan,
        ?int $idPengguna = null,
        ?string $catatan = null,
    ): DetailTransaksi {
        if ($baris->id_transaksi !== $transaksi->id_transaksi) {
            throw new ApiException('Barang tidak termasuk transaksi ini.', 'NOT_FOUND', 404);
        }

        return DB::transaction(function () use ($transaksi, $baris, $tujuan, $idPengguna, $catatan): DetailTransaksi {
            $asal = $baris->statusBarang();

            if (! $asal->bisaBerubahKe($tujuan)) {
                throw new ApiException(
                    sprintf('Status barang %s tidak dapat diubah menjadi %s.', $asal->label(), $tujuan->label()),
                    'VALIDATION_ERROR',
                    422,
                    ['status_barang' => ['Perubahan status tidak diizinkan.']],
                );
            }

            if ($tujuan === StatusBarang::SudahDiantar) {
                $this->pastikanBiayaAngkutTerisi($transaksi);
            }

            $sebelum = ['status_barang' => $asal->value];
            $baris->forceFill(['status_barang' => $tujuan->value])->save();

            if ($tujuan === StatusBarang::SudahDiantar) {
                $produk = Stok::query()->lockForUpdate()->find($baris->id_produk);

                if ($produk === null) {
                    throw new ApiException('Produk tidak ditemukan.', 'NOT_FOUND', 404);
                }

                // Lepas reservasi sebelum memotong stok fisik secara permanen.
                $produk->forceFill([
                    'kuantitas_dipesan' => max(0, (int) ($produk->kuantitas_dipesan ?? 0) - (int) $baris->jumlah),
                ])->save();

                $this->mutasi->catat(
                    $produk,
                    -1 * (int) $baris->jumlah,
                    JenisMutasiStok::Penjualan,
                    'transaksi',
                    $transaksi->id_transaksi,
                    $idPengguna,
                    $catatan ?? 'Konfirmasi pengantaran '.$transaksi->nomor_struk,
                );
            }

            $this->audit->catat(
                AuditService::BARANG_STATUS_UBAH,
                $baris,
                $sebelum,
                ['status_barang' => $tujuan->value, 'catatan' => $catatan],
                $idPengguna,
            );

            return $baris->refresh();
        });
    }

    /**
     * Isi biaya angkut (oleh Petugas Gudang) dan sinkronkan total tagihan.
     *
     * `total_pembayaran` dihitung ulang dari subtotal barang + biaya angkut,
     * kemudian status pembayaran & kembalian tunai ikut disesuaikan.
     */
    public function isiBiayaAngkut(Transaksi $transaksi, int $biayaAngkut, ?int $idPengguna = null): Transaksi
    {
        if ($biayaAngkut < 0) {
            throw new ApiException('Biaya angkut tidak boleh negatif.', 'VALIDATION_ERROR', 422, [
                'biaya_angkut' => ['Biaya angkut tidak boleh negatif.'],
            ]);
        }

        if (! $transaksi->perluDiantar()) {
            throw new ApiException(
                'Transaksi ini tidak memiliki barang yang perlu diantar.',
                'BIAYA_ANGKUT_TIDAK_RELEVAN',
                422,
                ['biaya_angkut' => ['Tidak ada barang yang diantar pada transaksi ini.']],
            );
        }

        $sebelum = [
            'biaya_angkut' => (int) $transaksi->biaya_angkut,
            'total_pembayaran' => (float) $transaksi->total_pembayaran,
        ];

        $subtotalBarang = (int) $transaksi->detail()->sum('sub_total');
        $totalPembayaran = $subtotalBarang + $biayaAngkut;

        $jumlahBayar = $transaksi->jumlah_bayar !== null ? (float) $transaksi->jumlah_bayar : null;
        $statusPembayaran = $transaksi->status_pembayaran;
        $kembalian = (float) $transaksi->kembalian;

        if ($transaksi->jenis_pembayaran === JenisPembayaran::Tunai && $jumlahBayar !== null) {
            if ($jumlahBayar < $totalPembayaran) {
                $statusPembayaran = StatusPembayaran::BelumLunas->value;
                $kembalian = 0.0;
            } else {
                $statusPembayaran = StatusPembayaran::Lunas->value;
                $kembalian = $jumlahBayar - $totalPembayaran;
            }
        }

        $transaksi->forceFill([
            'biaya_angkut' => $biayaAngkut,
            'total_pembayaran' => $totalPembayaran,
            'status_pembayaran' => $statusPembayaran,
            'kembalian' => $kembalian,
        ])->save();

        $transaksi->pengiriman()->update(['biaya_angkut' => $biayaAngkut]);

        $this->audit->catat(
            AuditService::BIAYA_ANGKUT_UBAH,
            $transaksi,
            $sebelum,
            [
                'biaya_angkut' => $biayaAngkut,
                'total_pembayaran' => $totalPembayaran,
            ],
            $idPengguna,
        );

        return $transaksi->refresh();
    }

    /**
     * Batalkan transaksi (khusus OWNER). Stok dikembalikan HANYA untuk barang
     * yang stoknya sudah terpotong (B10).
     */
    public function batalkan(Transaksi $transaksi, string $alasan, ?int $idPengguna = null): Transaksi
    {
        if (trim($alasan) === '') {
            throw new ApiException('Alasan pembatalan wajib diisi.', 'VALIDATION_ERROR', 422, [
                'alasan' => ['Alasan pembatalan wajib diisi.'],
            ]);
        }

        return DB::transaction(function () use ($transaksi, $alasan, $idPengguna): Transaksi {
            $sudahKeluar = $transaksi->detailSudahKeluar()->get();

            foreach ($sudahKeluar as $baris) {
                $produk = Stok::query()->lockForUpdate()->find($baris->id_produk);

                if ($produk !== null) {
                    $this->mutasi->catat(
                        $produk,
                        (int) $baris->jumlah,
                        JenisMutasiStok::PembatalanPenjualan,
                        'transaksi',
                        $transaksi->id_transaksi,
                        $idPengguna,
                        'Batal: '.$alasan,
                    );
                }
            }

            // Lepas reservasi untuk barang yang masih menunggu/gagal diantar.
            $masihDipesan = $transaksi->detail()
                ->whereIn('status_barang', [
                    StatusBarang::MenungguDiantar->value,
                    StatusBarang::GagalDiantar->value,
                ])
                ->get();

            foreach ($masihDipesan as $baris) {
                $produk = Stok::query()->lockForUpdate()->find($baris->id_produk);

                if ($produk !== null) {
                    $produk->forceFill([
                        'kuantitas_dipesan' => max(0, (int) ($produk->kuantitas_dipesan ?? 0) - (int) $baris->jumlah),
                    ])->save();
                }
            }

            $this->audit->catat(
                AuditService::SALE_VOID,
                $transaksi,
                ['nomor_struk' => $transaksi->nomor_struk],
                ['alasan' => $alasan, 'barang_dikembalikan' => $sudahKeluar->count()],
                $idPengguna,
            );

            // Soft delete: nomor struk tidak pernah dipakai ulang.
            $transaksi->delete();

            return $transaksi;
        });
    }

    /**
     * @param  list<array{produk: Stok, jumlah: int}>  $daftar
     */
    private function reservasiStok(array $daftar): void
    {
        foreach ($daftar as $satu) {
            $satu['produk']->forceFill([
                'kuantitas_dipesan' => (int) ($satu['produk']->kuantitas_dipesan ?? 0) + $satu['jumlah'],
            ])->save();
        }
    }

    /**
     * @param  list<array{produk: Stok, jumlah: int}>  $daftar
     */
    private function potongStok(array $daftar, Transaksi $transaksi, ?int $idPengguna): void
    {
        foreach ($daftar as $satu) {
            $this->mutasi->pastikanCukup($satu['produk'], $satu['jumlah']);

            $this->mutasi->catat(
                $satu['produk'],
                -1 * $satu['jumlah'],
                JenisMutasiStok::Penjualan,
                'transaksi',
                $transaksi->id_transaksi,
                $idPengguna,
                'Penjualan '.$transaksi->nomor_struk,
            );
        }
    }

    private function cariPelanggan(?int $idPelanggan): ?Pelanggan
    {
        if ($idPelanggan === null) {
            return null;
        }

        $pelanggan = Pelanggan::query()->find($idPelanggan);

        if ($pelanggan === null) {
            throw new ApiException('Pelanggan tidak ditemukan.', 'NOT_FOUND', 404, [
                'id_pelanggan' => ['Pelanggan tidak ditemukan.'],
            ]);
        }

        return $pelanggan;
    }

    /**
     * Barang yang perlu diantar wajib punya pelanggan beralamat (K-02).
     *
     * @param  list<array{status_barang: string}>  $baris
     */
    private function pastikanTujuanPengantaran(array $baris, ?Pelanggan $pelanggan): void
    {
        $adaAntar = collect($baris)->contains(
            fn (array $satu): bool => $satu['status_barang'] === StatusBarang::MenungguDiantar->value,
        );

        if (! $adaAntar) {
            return;
        }

        if ($pelanggan === null) {
            throw new ApiException(
                'Barang yang perlu diantar wajib menyertakan pelanggan beserta alamatnya.',
                'ALAMAT_WAJIB',
                422,
                ['id_pelanggan' => ['Pelanggan wajib diisi untuk barang yang diantar.']],
            );
        }

        if (! $pelanggan->punyaAlamat()) {
            throw new ApiException(
                'Alamat pelanggan wajib diisi untuk barang yang perlu diantar.',
                'ALAMAT_WAJIB',
                422,
                ['id_pelanggan' => ['Alamat pelanggan wajib diisi.']],
            );
        }
    }

    /**
     * Biaya pengiriman hanya dipakai bila transaksi memang memerlukan pengantaran.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array{status_barang: string}>  $baris
     */
    private function hitungBiayaPengiriman(array $data, array $baris): int
    {
        $biaya = max(0, (int) ($data['biaya_angkut'] ?? 0));

        $butuhPengiriman = $biaya > 0
            || (bool) ($data['requires_delivery'] ?? false)
            || collect($baris)->contains(
                fn (array $item): bool => $item['status_barang'] === StatusBarang::MenungguDiantar->value,
            );

        return $butuhPengiriman ? $biaya : 0;
    }

    /**
     * @return array{0: StatusPembayaran, 1: float}
     */
    private function hitungPembayaran(JenisPembayaran $jenis, int $total, float|int|string|null $jumlahBayar): array
    {
        if ($jenis === JenisPembayaran::Tempo) {
            return [StatusPembayaran::BelumLunas, 0.0];
        }

        // QRIS/TRANSFER: referensi OPSIONAL (D-08=B), kembalian selalu 0.
        if (! $jenis->hasChange()) {
            return [StatusPembayaran::Lunas, 0.0];
        }

        // TUNAI tanpa jumlah_bayar: transaksi tetap dicatat sebagai BELUM_LUNAS
        // (perilaku lama: `jumlah_bayar` opsional, kembalian 0).
        if ($jumlahBayar === null) {
            return [StatusPembayaran::BelumLunas, 0.0];
        }

        $bayar = (float) $jumlahBayar;

        if ($bayar < $total) {
            throw new ApiException(
                'Jumlah bayar kurang dari total pembayaran.',
                'PEMBAYARAN_KURANG',
                422,
                ['jumlah_bayar' => ['Jumlah bayar kurang dari total.']],
            );
        }

        return [StatusPembayaran::Lunas, $bayar - $total];
    }

    private function pastikanBiayaAngkutTerisi(Transaksi $transaksi): void
    {
        if (! $transaksi->perluDiantar()) {
            return;
        }

        // Biaya angkut boleh 0 — namun kolom tetap wajib bernilai angka;
        // default 0 sudah memenuhi aturan B7.
        if ($transaksi->biaya_angkut === null) {
            throw new ApiException(
                'Biaya angkut wajib diisi sebelum barang dinyatakan sudah diantar.',
                'BIAYA_ANGKUT_WAJIB',
                422,
                ['biaya_angkut' => ['Biaya angkut wajib diisi.']],
            );
        }
    }
}
