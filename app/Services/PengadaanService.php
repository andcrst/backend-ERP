<?php

namespace App\Services;

use App\Enums\JenisMutasiStok;
use App\Enums\KeputusanPengadaan;
use App\Enums\StatusPengadaan;
use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Models\Pengadaan;
use App\Models\PengadaanItem;
use App\Models\Stok;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;

/**
 * Pengadaan 4 tahap (D-19).
 *
 * Multi-level approval (Gudang -> Finance -> Owner -> Gudang):
 * Ajukan (GUDANG, DIAJUKAN) → verifikasi Finance (VERIFIKASI_FINANCE) →
 * persetujuan Owner (DISETUJUI) → terima (GUDANG, via PenerimaanService) →
 * tutup (FINANCE/OWNER).
 *
 * Aturan kunci:
 * - Gudang TIDAK boleh menyetujui/menutup pengadaannya sendiri (P5).
 * - Pengadaan tidak pernah menyentuh stok; stok hanya naik lewat posting penerimaan.
 * - Penolakan/revisi WAJIB beralasan agar riwayatnya dapat diaudit.
 * - Penutupan hanya boleh setelah barang diterima dan pengadaan `DITERIMA`.
 */
class PengadaanService
{
    public function __construct(
        private readonly NomorDokumenService $nomor,
        private readonly AuditService $audit,
        private readonly StokMutasiService $mutasi,
        private readonly FcmNotificationService $fcm,
    ) {}

    /**
     * Ajukan pengadaan baru (GUDANG).
     *
     * @param  array{
     *     tanggal_pengadaan?: string|null,
     *     tanggal_kebutuhan?: string|null,
     *     id_supplier?: int|null,
     *     alasan?: string|null,
     *     item: list<array{id_produk:int, jumlah_diminta:int, perkiraan_harga?:int|null, catatan?:string|null}>
     * }  $data
     */
    public function ajukan(array $data, ?int $idPengaju = null): Pengadaan
    {
        return DB::transaction(function () use ($data, $idPengaju): Pengadaan {
            $supplier = $this->cariSupplier($data['id_supplier'] ?? null);
            $baris = $this->gabungItem($data['item']);

            $this->pastikanProdukAda(array_keys($baris));

            $pengadaan = Pengadaan::create([
                'nomor_pengadaan' => $this->nomor->pengadaan(),
                'tanggal_pengadaan' => $data['tanggal_pengadaan'] ?? now()->toDateString(),
                'tanggal_kebutuhan' => $data['tanggal_kebutuhan'] ?? null,
                'id_supplier' => $supplier?->id_supplier,
                'id_pengaju' => $idPengaju ?? (int) auth()->id(),
                'status' => StatusPengadaan::Diajukan->value,
                'alasan' => $data['alasan'] ?? null,
            ]);

            foreach ($baris as $idProduk => $satu) {
                $pengadaan->item()->create([
                    'id_produk' => $idProduk,
                    'jumlah_diminta' => $satu['jumlah_diminta'],
                    'perkiraan_harga' => $satu['perkiraan_harga'],
                    'jumlah_diterima' => 0,
                    'catatan' => $satu['catatan'],
                ]);
            }

            $this->audit->catat(
                AuditService::PENGAJUAN_PENGADAAN,
                $pengadaan,
                null,
                [
                    'nomor_pengadaan' => $pengadaan->nomor_pengadaan,
                    'id_supplier' => $pengadaan->id_supplier,
                    'barang' => $baris,
                ],
                $idPengaju,
            );

            $nomorPo = $pengadaan->nomor_pengadaan;
            $poId = (string) $pengadaan->id_pengadaan;
            DB::afterCommit(function () use ($nomorPo, $poId): void {
                $this->fcm->sendToRole(
                    UserRole::Finance,
                    'Pengajuan PO Baru',
                    "PO {$nomorPo} telah diajukan oleh Gudang dan menunggu verifikasi Finance.",
                    [
                        'type' => 'procurement_finance',
                        'reference_id' => $poId,
                        'target_route' => '/finance',
                    ],
                );
            });

            return $pengadaan->load('item.produk', 'pengaju', 'supplier');
        });
    }

    /**
     * Ajukan ulang setelah REVISI/DITOLAK (GUDANG).
     *
     * @param  array{item: list<array{id_produk:int, jumlah_diminta:int, perkiraan_harga?:int|null, catatan?:string|null}>, alasan?:string|null, id_supplier?:int|null, tanggal_kebutuhan?:string|null}  $data
     */
    public function ajukanUlang(Pengadaan $pengadaan, array $data, ?int $idPengguna = null): Pengadaan
    {
        if (! $pengadaan->status->dapatDiajukanUlang()) {
            throw new ApiException(
                'Pengadaan berstatus '.$pengadaan->status->label().' tidak dapat diajukan ulang.',
                'VALIDATION_ERROR',
                422,
                ['status' => ['Hanya pengadaan DITOLAK atau REVISI yang dapat diajukan ulang.']],
            );
        }

        return DB::transaction(function () use ($pengadaan, $data, $idPengguna): Pengadaan {
            $baris = $this->gabungItem($data['item']);

            $this->pastikanProdukAda(array_keys($baris));

            // Ganti seluruh baris — riwayat keputusan tetap tersimpan di kolom pengadaan.
            $pengadaan->item()->delete();

            foreach ($baris as $idProduk => $satu) {
                $pengadaan->item()->create([
                    'id_produk' => $idProduk,
                    'jumlah_diminta' => $satu['jumlah_diminta'],
                    'perkiraan_harga' => $satu['perkiraan_harga'],
                    'jumlah_diterima' => 0,
                    'catatan' => $satu['catatan'],
                ]);
            }

            $sebelum = [
                'status' => $pengadaan->status->value,
                'catatan_keputusan' => $pengadaan->catatan_keputusan,
            ];

            $pengadaan->forceFill([
                'status' => StatusPengadaan::Diajukan->value,
                'id_supplier' => $data['id_supplier'] ?? $pengadaan->id_supplier,
                'tanggal_kebutuhan' => $data['tanggal_kebutuhan'] ?? $pengadaan->tanggal_kebutuhan,
                'alasan' => $data['alasan'] ?? $pengadaan->alasan,
                'id_penyetuju' => null,
                'disetujui_finance_oleh' => null,
                'tanggal_verifikasi_finance' => null,
                'disetujui_owner_oleh' => null,
                'tanggal_approval_owner' => null,
                'catatan_keputusan' => null,
                'catatan_penolakan' => null,
                'diputuskan_at' => null,
            ])->save();

            $this->audit->catat(
                AuditService::PENGAJUAN_PENGADAAN,
                $pengadaan,
                $sebelum,
                ['status' => StatusPengadaan::Diajukan->value],
                $idPengguna,
            );

            return $pengadaan->refresh()->load('item.produk', 'pengaju', 'supplier');
        });
    }

    /**
     * Putuskan pengajuan tahap Finance: DIAJUKAN -> VERIFIKASI_FINANCE / DITOLAK / REVISI.
     */
    public function putuskan(
        Pengadaan $pengadaan,
        KeputusanPengadaan $keputusan,
        ?string $catatan = null,
        ?int $idPenyetuju = null,
    ): Pengadaan {
        return $this->prosesKeputusan(
            $pengadaan,
            $keputusan,
            StatusPengadaan::Diajukan,
            StatusPengadaan::VerifikasiFinance,
            $catatan,
            $idPenyetuju,
            isOwnerStage: false,
        );
    }

    /**
     * Putuskan pengajuan tahap Owner: VERIFIKASI_FINANCE -> DISETUJUI / DITOLAK / REVISI.
     */
    public function putuskanOwner(
        Pengadaan $pengadaan,
        KeputusanPengadaan $keputusan,
        ?string $catatan = null,
        ?int $idPenyetuju = null,
    ): Pengadaan {
        return $this->prosesKeputusan(
            $pengadaan,
            $keputusan,
            StatusPengadaan::VerifikasiFinance,
            StatusPengadaan::Disetujui,
            $catatan,
            $idPenyetuju,
            isOwnerStage: true,
        );
    }

    private function prosesKeputusan(
        Pengadaan $pengadaan,
        KeputusanPengadaan $keputusan,
        StatusPengadaan $statusWajib,
        StatusPengadaan $statusSetuju,
        ?string $catatan,
        ?int $idPenyetuju,
        bool $isOwnerStage,
    ): Pengadaan {
        if ($pengadaan->status !== $statusWajib) {
            throw new ApiException(
                sprintf(
                    'Pengadaan berstatus %s tidak dapat diputuskan pada tahap ini (harus %s).',
                    $pengadaan->status->label(),
                    $statusWajib->value,
                ),
                'VALIDATION_ERROR',
                422,
                ['status' => [sprintf('Hanya pengadaan %s yang dapat diputuskan.', $statusWajib->value)]],
            );
        }

        $catatan = $catatan === null ? null : trim($catatan);

        if ($keputusan->wajibAlasan() && ($catatan === null || $catatan === '')) {
            throw new ApiException(
                'Alasan wajib diisi untuk penolakan atau permintaan revisi.',
                'VALIDATION_ERROR',
                422,
                [
                    'catatan_penolakan' => ['Alasan wajib diisi.'],
                    'catatan' => ['Alasan wajib diisi.'],
                ],
            );
        }

        $penyetuju = $idPenyetuju ?? (int) auth()->id();

        // Pemisahan tugas: pengaju tidak boleh memutuskan pengadaannya sendiri (P5).
        if ((int) $pengadaan->id_pengaju === $penyetuju) {
            throw new ApiException(
                'Pengaju tidak boleh menyetujui pengadaannya sendiri.',
                'FORBIDDEN',
                403,
            );
        }

        return DB::transaction(function () use ($pengadaan, $keputusan, $statusSetuju, $catatan, $penyetuju, $isOwnerStage): Pengadaan {
            $sebelum = ['status' => $pengadaan->status->value];
            $statusBaru = $keputusan === KeputusanPengadaan::Setujui ? $statusSetuju : $keputusan->statusBaru();
            $waktu = now();

            $updates = [
                'status' => $statusBaru->value,
                'id_penyetuju' => $penyetuju,
                'catatan_keputusan' => $catatan,
                'diputuskan_at' => $waktu,
            ];

            if ($keputusan === KeputusanPengadaan::Setujui && ! $isOwnerStage) {
                $updates['disetujui_finance_oleh'] = $penyetuju;
                $updates['tanggal_verifikasi_finance'] = $waktu;
            } elseif ($keputusan === KeputusanPengadaan::Setujui && $isOwnerStage) {
                $updates['disetujui_owner_oleh'] = $penyetuju;
                $updates['tanggal_approval_owner'] = $waktu;
            } elseif ($keputusan === KeputusanPengadaan::Tolak) {
                $updates['catatan_penolakan'] = $catatan;
            }

            $pengadaan->forceFill($updates)->save();

            $this->audit->catat(
                $keputusan === KeputusanPengadaan::Setujui
                    ? AuditService::PENGADAAN_SETUJUI
                    : AuditService::PENGADAAN_TOLAK,
                $pengadaan,
                $sebelum,
                [
                    'tahap' => $isOwnerStage ? 'OWNER' : 'FINANCE',
                    'keputusan' => $keputusan->value,
                    'status' => $pengadaan->status->value,
                    'catatan' => $catatan,
                ],
                $penyetuju,
            );

            if ($keputusan === KeputusanPengadaan::Setujui && ! $isOwnerStage) {
                $nomorPo = $pengadaan->nomor_pengadaan;
                $poId = (string) $pengadaan->id_pengadaan;
                DB::afterCommit(function () use ($nomorPo, $poId): void {
                    $this->fcm->sendToRole(
                        UserRole::Owner,
                        'Approval Akhir PO',
                        "PO {$nomorPo} telah diverifikasi Finance dan menunggu persetujuan Owner.",
                        [
                            'type' => 'procurement_owner_approval',
                            'reference_id' => $poId,
                            'target_route' => '/owner',
                        ],
                    );
                });
            }

            return $pengadaan->refresh()->load(Pengadaan::LIST_RELATIONS);
        });
    }

    /**
     * Tutup pengadaan (FINANCE/OWNER) — hanya setelah barang diterima.
     */
    public function tutup(Pengadaan $pengadaan, ?string $catatan = null, ?int $idPengguna = null): Pengadaan
    {
        if (! $pengadaan->status->dapatDitutup()) {
            throw new ApiException(
                'Pengadaan belum diterima sehingga belum dapat ditutup.',
                'PENGADAAN_BELUM_DITERIMA',
                422,
                ['status' => ['Hanya pengadaan DITERIMA yang dapat ditutup.']],
            );
        }

        return DB::transaction(function () use ($pengadaan, $catatan, $idPengguna): Pengadaan {
            $sebelum = ['status' => $pengadaan->status->value];

            $pengadaan->forceFill([
                'status' => StatusPengadaan::Ditutup->value,
                'ditutup_at' => now(),
                'catatan_keputusan' => $catatan ?? $pengadaan->catatan_keputusan,
            ])->save();

            $this->audit->catat(
                AuditService::PENGADAAN_TUTUP,
                $pengadaan,
                $sebelum,
                ['status' => StatusPengadaan::Ditutup->value],
                $idPengguna,
            );

            return $pengadaan->refresh()->load('item.produk', 'pengaju', 'penyetuju', 'supplier');
        });
    }

    /**
     * Terima barang parsial atau penuh langsung dari PO yang disetujui (GUDANG).
     *
     * @param  list<array{id_item?:int|null, id_produk?:int|null, jumlah_diterima:int, catatan?:string|null}>|null  $items
     */
    public function terimaParsial(
        Pengadaan $pengadaan,
        ?array $items = null,
        ?int $idPengguna = null,
    ): Pengadaan {
        return DB::transaction(function () use ($pengadaan, $items, $idPengguna): Pengadaan {
            $locked = Pengadaan::query()
                ->lockForUpdate()
                ->with('item')
                ->findOrFail($pengadaan->id_pengadaan);

            if (! $locked->status->dapatDiterima()) {
                throw new ApiException(
                    'Pengadaan berstatus '.$locked->status->label().' tidak dapat menerima barang.',
                    'PENGAADAAN_BELUM_DISETUJUI',
                    422,
                    ['status' => ['Hanya pengadaan DISETUJUI atau DITERIMA_SEBAGIAN yang dapat diterima.']],
                );
            }

            /** @var array<int, PengadaanItem> $byItemId */
            $byItemId = $locked->item->keyBy('id_item')->all();
            /** @var array<int, PengadaanItem> $byProdukId */
            $byProdukId = $locked->item->keyBy('id_produk')->all();

            // Fallback penerimaan penuh sisa jika payload tanpa array `items`.
            $barisMasuk = $items ?? $locked->item->map(fn (PengadaanItem $row): array => [
                'id_item' => (int) $row->id_item,
                'jumlah_diterima' => $row->sisa(),
                'catatan' => null,
            ])->all();

            $mutasiStok = [];
            $totalDiterimaSesi = 0;

            foreach ($barisMasuk as $idx => $entry) {
                $targetItem = null;
                if (isset($entry['id_item'])) {
                    $targetItem = $byItemId[(int) $entry['id_item']] ?? null;
                } elseif (isset($entry['id_produk'])) {
                    $targetItem = $byProdukId[(int) $entry['id_produk']] ?? null;
                }

                if ($targetItem === null) {
                    throw new ApiException(
                        'Item pengadaan tidak ditemukan pada PO ini.',
                        'VALIDATION_ERROR',
                        422,
                        ["items.$idx.id_item" => ['Item tidak termasuk dalam PO ini.']],
                    );
                }

                $qtyBaru = (int) ($entry['jumlah_diterima'] ?? 0);
                if ($qtyBaru < 0) {
                    throw new ApiException(
                        'Jumlah diterima tidak boleh negatif.',
                        'VALIDATION_ERROR',
                        422,
                        ["items.$idx.jumlah_diterima" => ['Minimal 0.']],
                    );
                }

                $sisa = $targetItem->sisa();
                if ($targetItem->jumlah_diterima + $qtyBaru > $targetItem->jumlah_diminta) {
                    throw new ApiException(
                        sprintf(
                            'Jumlah diterima melebihi sisa pesanan (%d unit tersisa).',
                            $sisa,
                        ),
                        'VALIDATION_ERROR',
                        422,
                        ["items.$idx.jumlah_diterima" => ["Maksimal {$sisa} unit tersisa."]],
                    );
                }

                $catatan = isset($entry['catatan']) ? trim((string) $entry['catatan']) : null;
                if ($catatan !== null && $catatan !== '') {
                    $targetItem->catatan_penerimaan = $catatan;
                }

                if ($qtyBaru > 0) {
                    $targetItem->jumlah_diterima += $qtyBaru;
                    $totalDiterimaSesi += $qtyBaru;
                    $mutasiStok[] = [
                        'id_produk' => (int) $targetItem->id_produk,
                        'jumlah' => $qtyBaru,
                        'jenis' => JenisMutasiStok::Penerimaan,
                        'referensi_tipe' => 'pengadaan',
                        'referensi_id' => $locked->id_pengadaan,
                        'catatan' => 'Penerimaan PO '.$locked->nomor_pengadaan,
                    ];
                }

                if ($targetItem->isDirty()) {
                    $targetItem->save();
                }
            }

            if ($totalDiterimaSesi <= 0) {
                throw new ApiException(
                    'Minimal satu item harus memiliki jumlah diterima lebih dari 0.',
                    'VALIDATION_ERROR',
                    422,
                    ['items' => ['Minimal satu item harus diterima > 0.']],
                );
            }

            $this->mutasi->catatBanyak($mutasiStok, $idPengguna);

            $lengkap = $locked->lengkapDiterima();
            $locked->forceFill([
                'status' => $lengkap
                    ? StatusPengadaan::Diterima->value
                    : StatusPengadaan::DiterimaSebagian->value,
                'status_tindak_lanjut' => $lengkap ? null : 'MENUNGGU_FINANCE',
                'diterima_at' => $lengkap ? now() : $locked->diterima_at,
            ])->save();

            $this->audit->catat(
                AuditService::PENGAJUAN_PENGADAAN,
                $locked,
                null,
                [
                    'aksi' => 'TERIMA_BARANG',
                    'status' => $locked->status->value,
                    'total_diterima_sesi' => $totalDiterimaSesi,
                ],
                $idPengguna,
            );

            $this->notifyReceiptStatus($locked, $lengkap);

            return $locked->refresh()->load(Pengadaan::LIST_RELATIONS);
        });
    }

    /**
     * Catat tindak lanjut Finance/Owner untuk PO DITERIMA_SEBAGIAN.
     */
    public function tindakLanjutFinance(
        Pengadaan $pengadaan,
        string $catatanFinance,
        ?int $idPengguna = null,
    ): Pengadaan {
        if ($pengadaan->status !== StatusPengadaan::DiterimaSebagian) {
            throw new ApiException(
                'Tindak lanjut hanya berlaku untuk pengadaan berstatus DITERIMA_SEBAGIAN.',
                'VALIDATION_ERROR',
                422,
                ['status' => ['Hanya pengadaan DITERIMA_SEBAGIAN yang dapat ditindaklanjuti.']],
            );
        }

        $cleanNote = trim($catatanFinance);
        if ($cleanNote === '') {
            throw new ApiException(
                'Catatan tindak lanjut Finance wajib diisi.',
                'VALIDATION_ERROR',
                422,
                ['catatan_finance' => ['Catatan tindak lanjut wajib diisi.']],
            );
        }

        return DB::transaction(function () use ($pengadaan, $cleanNote, $idPengguna): Pengadaan {
            $pengadaan->forceFill([
                'catatan_finance' => $cleanNote,
                'status_tindak_lanjut' => 'DIKONFIRMASI_SUPPLIER',
            ])->save();

            $this->audit->catat(
                AuditService::PENGADAAN_SETUJUI,
                $pengadaan,
                null,
                [
                    'aksi' => 'TINDAK_LANJUT_SUPPLIER',
                    'status_tindak_lanjut' => 'DIKONFIRMASI_SUPPLIER',
                    'catatan_finance' => $cleanNote,
                ],
                $idPengguna,
            );

            $nomorPo = $pengadaan->nomor_pengadaan;
            $poId = (string) $pengadaan->id_pengadaan;
            DB::afterCommit(function () use ($nomorPo, $poId): void {
                $this->fcm->sendToRole(
                    UserRole::Gudang,
                    'Tindak Lanjut PO Dikonfirmasi',
                    "Finance telah mengonfirmasi supplier untuk PO {$nomorPo}. Silakan verifikasi barang susulan.",
                    [
                        'type' => 'procurement_receive',
                        'reference_id' => $poId,
                        'target_route' => '/scm/procurement',
                    ],
                );
            });

            return $pengadaan->refresh()->load(Pengadaan::LIST_RELATIONS);
        });
    }

    /**
     * Tandai pengadaan sudah menerima barang (dipanggil PenerimaanService).
     */
    public function tandaiDiterima(Pengadaan $pengadaan): void
    {
        if (! $pengadaan->status->dapatDiterima()) {
            throw new ApiException(
                'Pengadaan belum disetujui sehingga barang tidak dapat diterima.',
                'PENGAADAAN_BELUM_DISETUJUI',
                422,
                ['id_pengadaan' => ['Pengadaan belum disetujui.']],
            );
        }

        $lengkap = $pengadaan->lengkapDiterima();
        $pengadaan->forceFill([
            'status' => $lengkap
                ? StatusPengadaan::Diterima->value
                : StatusPengadaan::DiterimaSebagian->value,
            'status_tindak_lanjut' => $lengkap ? null : 'MENUNGGU_FINANCE',
            'diterima_at' => $lengkap ? now() : $pengadaan->diterima_at,
        ])->save();

        $this->notifyReceiptStatus($pengadaan, $lengkap);
    }

    private function notifyReceiptStatus(Pengadaan $pengadaan, bool $lengkap): void
    {
        $nomorPo = $pengadaan->nomor_pengadaan;
        $poId = (string) $pengadaan->id_pengadaan;

        DB::afterCommit(function () use ($nomorPo, $poId, $lengkap): void {
            if ($lengkap) {
                $this->fcm->sendToRole(
                    UserRole::Finance,
                    'Penerimaan Barang PO Lengkap',
                    "Barang PO {$nomorPo} telah diterima lengkap oleh Gudang.",
                    [
                        'type' => 'procurement_received',
                        'reference_id' => $poId,
                        'target_route' => '/finance',
                    ],
                );

                return;
            }

            $this->fcm->sendToRole(
                UserRole::Finance,
                'Penerimaan PO Sebagian',
                "PO {$nomorPo} diterima sebagian (kurang/rusak). Perlu tindak lanjut ke supplier.",
                [
                    'type' => 'procurement_partial',
                    'reference_id' => $poId,
                    'target_route' => '/finance',
                ],
            );
        });
    }

    private function cariSupplier(?int $idSupplier): ?Supplier
    {
        if ($idSupplier === null) {
            return null;
        }

        $supplier = Supplier::query()->find($idSupplier);

        if ($supplier === null) {
            throw new ApiException('Supplier tidak ditemukan.', 'NOT_FOUND', 404, [
                'id_supplier' => ['Supplier tidak ditemukan.'],
            ]);
        }

        return $supplier;
    }

    /**
     * Gabungkan baris duplikat per produk.
     *
     * @param  list<array{id_produk:int, jumlah_diminta:int, perkiraan_harga?:int|null, catatan?:string|null}>  $item
     * @return array<int, array{jumlah_diminta:int, perkiraan_harga:int|null, catatan:string|null}>
     */
    private function gabungItem(array $item): array
    {
        $ids = array_values(array_unique(array_map(fn ($s) => (int) $s['id_produk'], $item)));
        $hargaModalMap = Stok::query()
            ->whereIn('id_produk', $ids)
            ->pluck('harga_modal', 'id_produk');

        $hasil = [];

        foreach ($item as $satu) {
            $idProduk = (int) $satu['id_produk'];
            $perkiraanHarga = isset($satu['perkiraan_harga']) && (int) $satu['perkiraan_harga'] > 0
                ? (int) $satu['perkiraan_harga']
                : (int) ($hargaModalMap[$idProduk] ?? 0);

            $hasil[$idProduk] ??= [
                'jumlah_diminta' => 0,
                'perkiraan_harga' => $perkiraanHarga,
                'catatan' => $satu['catatan'] ?? null,
            ];

            $hasil[$idProduk]['jumlah_diminta'] += (int) $satu['jumlah_diminta'];
        }

        return $hasil;
    }

    /**
     * @param  list<int>  $ids
     */
    private function pastikanProdukAda(array $ids): void
    {
        $ada = Stok::query()->whereIn('id_produk', $ids)->count();

        if ($ada !== count($ids)) {
            throw new ApiException(
                'Ada produk yang tidak ditemukan pada tabel stok.',
                'NOT_FOUND',
                404,
                ['item' => ['Produk tidak ditemukan.']],
            );
        }
    }
}
