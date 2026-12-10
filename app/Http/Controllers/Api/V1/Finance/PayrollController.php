<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\GeneratePayrollRequest;
use App\Http\Resources\PayrollResource;
use App\Models\Payroll;
use App\Services\PayrollService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Manajemen penggajian karyawan (Finance/Owner) & riwayat slip gaji pribadi.
 */
class PayrollController extends Controller
{
    public function __construct(private readonly PayrollService $payroll) {}

    public function index(Request $request): JsonResponse
    {
        return $this->daftar($request, null, 'Daftar slip gaji karyawan.');
    }

    public function generate(GeneratePayrollRequest $request): JsonResponse
    {
        $data = $request->validated();

        $slip = $this->payroll->generateMonthlyPayroll(
            (int) $data['user_id'],
            (int) $data['periode_bulan'],
            (int) $data['periode_tahun'],
            (float) $data['gaji_pokok'],
            (float) ($data['total_potongan'] ?? 0),
            $data['catatan'] ?? null,
            array_key_exists('total_insentif', $data) ? (float) $data['total_insentif'] : null,
        );

        return ApiResponse::success(new PayrollResource($slip), 'Draf slip gaji berhasil dibuat.', 201);
    }

    public function show(Payroll $payroll): JsonResponse
    {
        $payroll->load(['user:id,name,email,role', 'diprosesOleh:id,name']);
        $payroll->setAttribute(
            'komponen_insentif',
            $this->payroll->rincianInsentif($payroll->user_id, $payroll->periode_bulan, $payroll->periode_tahun),
        );

        return ApiResponse::success(new PayrollResource($payroll), 'Detail slip gaji.');
    }

    public function bayar(Payroll $payroll): JsonResponse
    {
        $hasil = $this->payroll->processPayment($payroll, (int) auth()->id());

        return ApiResponse::success(
            new PayrollResource($hasil),
            'Pembayaran gaji berhasil diproses dan dicatat sebagai pengeluaran.',
        );
    }

    public function history(Request $request): JsonResponse
    {
        return $this->daftar($request, (int) auth()->id(), 'Riwayat slip gaji Anda.');
    }

    public function previewInsentif(Request $request): JsonResponse
    {
        $data = Validator::make($request->query(), [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'bulan' => ['required', 'integer', 'between:1,12'],
            'tahun' => ['required', 'integer', 'min:2000', 'max:2100'],
        ])->validate();
        $details = $this->payroll->rincianInsentif((int) $data['user_id'], (int) $data['bulan'], (int) $data['tahun']);
        return ApiResponse::success([
            'jumlah_trip' => $details['jumlah_trip'],
            'total_insentif' => $details['total_insentif'],
            'riwayat_delivery' => $details['riwayat_delivery'],
        ], 'Pratinjau insentif pengiriman.');
    }

    private function daftar(Request $request, ?int $userIdLock, string $pesan): JsonResponse
    {
        $perPage = min((int) $request->query('per_page', 20), 100);
        $userId = $userIdLock ?? ($request->filled('user_id') ? (int) $request->query('user_id') : null);

        $data = Payroll::query()
            ->with(['user:id,name,email,role', 'diprosesOleh:id,name'])
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->when($request->filled('periode_bulan'), fn ($q) => $q->where('periode_bulan', (int) $request->query('periode_bulan')))
            ->when($request->filled('periode_tahun'), fn ($q) => $q->where('periode_tahun', (int) $request->query('periode_tahun')))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('periode_tahun')
            ->orderByDesc('periode_bulan')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->through(function (Payroll $item): PayrollResource {
                $item->setAttribute('komponen_insentif', $this->payroll->rincianInsentif($item->user_id, $item->periode_bulan, $item->periode_tahun));
                return new PayrollResource($item);
            });

        return ApiResponse::paginated($data, $pesan);
    }
}
