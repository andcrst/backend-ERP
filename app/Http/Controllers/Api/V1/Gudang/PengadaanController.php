<?php

namespace App\Http\Controllers\Api\V1\Gudang;

use App\Enums\StatusPengadaan;
use App\Http\Controllers\Controller;
use App\Http\Requests\StorePengadaanRequest;
use App\Http\Resources\PengadaanResource;
use App\Models\Pengadaan;
use App\Services\PengadaanService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pengadaan tahap pengajuan (GUDANG) — D-19.
 *
 * Gudang hanya mengajukan; keputusan & penutupan ada di modul Finance.
 */
class PengadaanController extends Controller
{
    public function __construct(private readonly PengadaanService $pengadaan) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min((int) $request->query('per_page', 20), 100);

        $data = Pengadaan::query()
            ->with(Pengadaan::LIST_RELATIONS)
            ->withCount('item')
            ->betweenDates($request->query('dari'), $request->query('sampai'))
            ->when($request->query('status'), function ($q, $s) {
                $statuses = array_values(array_filter(array_map('trim', explode(',', (string) $s))));
                return count($statuses) > 1 ? $q->whereIn('status', $statuses) : $q->where('status', $statuses[0]);
            })
            ->when($request->query('id_supplier'), fn ($q, $id) => $q->where('id_supplier', $id))
            ->orderByDesc('tanggal_pengadaan')
            ->orderByDesc('id_pengadaan')
            ->paginate($perPage)
            ->through(fn (Pengadaan $item) => new PengadaanResource($item));

        return ApiResponse::paginated($data, 'Daftar pengadaan.');
    }

    /**
     * Ajukan pengadaan baru (G-01).
     */
    public function store(StorePengadaanRequest $request): JsonResponse
    {
        $pengadaan = $this->pengadaan->ajukan($request->validated());

        return ApiResponse::success(
            new PengadaanResource($pengadaan->load('item.produk', 'pengaju', 'supplier')),
            'Pengajuan pengadaan berhasil dibuat.',
            201,
        );
    }

    public function show(Pengadaan $pengadaan): JsonResponse
    {
        return ApiResponse::success(
            new PengadaanResource($pengadaan->load([
                ...Pengadaan::LIST_RELATIONS,
                'penerimaan',
            ])),
        );
    }

    /**
     * Ajukan ulang setelah REVISI/DITOLAK (G-02a).
     */
    public function ajukanUlang(StorePengadaanRequest $request, Pengadaan $pengadaan): JsonResponse
    {
        $hasil = $this->pengadaan->ajukanUlang($pengadaan, $request->validated());

        return ApiResponse::success(
            new PengadaanResource($hasil),
            'Pengajuan pengadaan berhasil diperbarui dan diajukan ulang.',
        );
    }

    /**
     * Sisa yang belum diterima per produk (G-02, penerimaan bertahap).
     */
    public function sisa(Pengadaan $pengadaan): JsonResponse
    {
        $pengadaan->load('item.produk');

        return ApiResponse::success([
            'id_pengadaan' => $pengadaan->id_pengadaan,
            'nomor_pengadaan' => $pengadaan->nomor_pengadaan,
            'status' => $pengadaan->status->value,
            'lengkap_diterima' => $pengadaan->lengkapDiterima(),
            'item' => $pengadaan->item->map(fn ($satu): array => [
                'id_produk' => (int) $satu->id_produk,
                'nama_produk' => $satu->produk?->nama_produk,
                'satuan' => $satu->produk?->satuan,
                'jumlah_diminta' => (int) $satu->jumlah_diminta,
                'jumlah_diterima' => (int) $satu->jumlah_diterima,
                'sisa' => $satu->sisa(),
            ])->all(),
        ], 'Sisa pengadaan.');
    }

    /**
     * Terima barang parsial atau penuh untuk PO DISETUJUI / DITERIMA_SEBAGIAN (GUDANG).
     */
    public function terima(Request $request, Pengadaan $pengadaan): JsonResponse
    {
        $validated = $request->validate([
            'items' => ['nullable', 'array', 'min:1'],
            'items.*.id_item' => ['nullable', 'integer'],
            'items.*.id_produk' => ['nullable', 'integer'],
            'items.*.jumlah_diterima' => ['required_with:items', 'integer', 'min:0'],
            'items.*.catatan' => ['nullable', 'string', 'max:500'],
        ]);

        $hasil = $this->pengadaan->terimaParsial(
            $pengadaan,
            $validated['items'] ?? null,
            (int) $request->user()?->id ?: null,
        );

        return ApiResponse::success(
            new PengadaanResource($hasil),
            $hasil->status === StatusPengadaan::Diterima
                ? 'Seluruh barang pengadaan telah diterima.'
                : 'Penerimaan sebagian tersimpan.',
        );
    }

    /**
     * Opsi status pengadaan untuk filter frontend.
     */
    public function opsiStatus(): JsonResponse
    {
        $hasil = [];

        foreach (StatusPengadaan::cases() as $status) {
            $hasil[$status->value] = $status->label();
        }

        return ApiResponse::success($hasil, 'Opsi status pengadaan.');
    }
}
