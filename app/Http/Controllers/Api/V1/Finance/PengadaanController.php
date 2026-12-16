<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Enums\KeputusanPengadaan;
use App\Enums\StatusPengadaan;
use App\Http\Controllers\Controller;
use App\Http\Requests\PutuskanPengadaanRequest;
use App\Http\Resources\PengadaanResource;
use App\Models\Pengadaan;
use App\Services\PengadaanService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Keputusan & penutupan pengadaan (FINANCE / OWNER) — D-19.
 *
 * GUDANG tidak boleh menyetujui/menutup pengadaannya sendiri (P5/P8).
 */
class PengadaanController extends Controller
{
    public function __construct(private readonly PengadaanService $pengadaan) {}

    /**
     * Daftar pengadaan yang menunggu keputusan.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min((int) $request->query('per_page', 20), 100);

        $data = Pengadaan::query()
            ->with(Pengadaan::LIST_RELATIONS)
            ->withCount('item')
            ->betweenDates($request->query('dari'), $request->query('sampai'))
            ->when(
                $request->query('status'),
                function ($q, $s) {
                    $statuses = array_values(array_filter(array_map(
                        fn ($item) => strtoupper(trim($item)),
                        explode(',', (string) $s),
                    )));
                    if ($statuses === [] || in_array('SEMUA', $statuses, true) || in_array('ALL', $statuses, true)) {
                        return $q;
                    }
                    return count($statuses) > 1 ? $q->whereIn('status', $statuses) : $q->where('status', $statuses[0]);
                },
            )
            ->orderByDesc('tanggal_pengadaan')
            ->orderByDesc('id_pengadaan')
            ->paginate($perPage)
            ->through(fn (Pengadaan $item) => new PengadaanResource($item));

        return ApiResponse::paginated($data, 'Daftar pengadaan.');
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
     * Setujui / tolak / minta revisi.
     */
    public function putuskan(PutuskanPengadaanRequest $request, Pengadaan $pengadaan): JsonResponse
    {
        $hasil = $this->pengadaan->putuskan(
            $pengadaan,
            KeputusanPengadaan::from($request->validated('keputusan')),
            $request->catatanKeputusan(),
        );

        return ApiResponse::success(
            new PengadaanResource($hasil),
            'Keputusan pengadaan tersimpan: '.$hasil->status->label().'.',
        );
    }

    /**
     * Tutup pengadaan — hanya setelah barang diterima.
     */
    public function tutup(Request $request, Pengadaan $pengadaan): JsonResponse
    {
        $hasil = $this->pengadaan->tutup(
            $pengadaan,
            $request->input('catatan'),
        );

        return ApiResponse::success(
            new PengadaanResource($hasil),
            'Pengadaan ditutup.',
        );
    }

    /**
     * Catat koordinasi tindak lanjut supplier untuk PO DITERIMA_SEBAGIAN.
     */
    public function tindakLanjut(Request $request, Pengadaan $pengadaan): JsonResponse
    {
        $validated = $request->validate([
            'catatan_finance' => ['required', 'string', 'max:1000'],
        ]);

        $hasil = $this->pengadaan->tindakLanjutFinance(
            $pengadaan,
            (string) $validated['catatan_finance'],
            (int) $request->user()?->id ?: null,
        );

        return ApiResponse::success(
            new PengadaanResource($hasil),
            'Tindak lanjut supplier berhasil dikonfirmasi.',
        );
    }

    /**
     * Opsi keputusan untuk frontend.
     */
    public function opsiKeputusan(): JsonResponse
    {
        return ApiResponse::success(KeputusanPengadaan::options(), 'Opsi keputusan pengadaan.');
    }
}
