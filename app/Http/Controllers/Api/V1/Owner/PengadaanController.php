<?php

namespace App\Http\Controllers\Api\V1\Owner;

use App\Enums\KeputusanPengadaan;
use App\Http\Controllers\Controller;
use App\Http\Requests\PutuskanPengadaanRequest;
use App\Http\Resources\PengadaanResource;
use App\Models\Pengadaan;
use App\Services\PengadaanService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Keputusan akhir pengadaan oleh OWNER (setelah verifikasi Finance).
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
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('id_supplier'), fn ($q, $id) => $q->where('id_supplier', $id))
            ->orderByDesc('tanggal_pengadaan')
            ->orderByDesc('id_pengadaan')
            ->paginate($perPage)
            ->through(fn (Pengadaan $item) => new PengadaanResource($item));

        return ApiResponse::paginated($data, 'Daftar pengadaan.');
    }

    public function putuskan(PutuskanPengadaanRequest $request, Pengadaan $pengadaan): JsonResponse
    {
        $hasil = $this->pengadaan->putuskanOwner(
            $pengadaan,
            KeputusanPengadaan::from($request->validated('keputusan')),
            $request->catatanKeputusan(),
        );

        return ApiResponse::success(
            new PengadaanResource($hasil),
            'Keputusan Owner tersimpan: '.$hasil->status->label().'.',
        );
    }
}
