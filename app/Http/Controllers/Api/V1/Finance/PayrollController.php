<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\GeneratePayrollRequest;
use App\Http\Resources\PayrollResource;
use App\Models\Payroll;
use App\Models\User;
use App\Services\PayrollService;
use App\Services\PengaturanService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Schema;

/**
 * Manajemen penggajian karyawan (Finance/Owner) & riwayat slip gaji pribadi.
 */
class PayrollController extends Controller
{
    public function __construct(
        private readonly PayrollService $payroll,
        private readonly PengaturanService $pengaturan,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->daftar($request, null, 'Daftar slip gaji karyawan.');
    }

    public function karyawan(Request $request): JsonResponse
    {
        $data = Validator::make($request->query(), [
            'role' => ['nullable', 'string', 'max:100'],
            'bulan' => ['nullable', 'integer', 'between:1,12'],
            'tahun' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'search' => ['nullable', 'string', 'max:100'],
        ])->validate();
        $bulan = (int) ($data['bulan'] ?? now()->month);
        $tahun = (int) ($data['tahun'] ?? now()->year);

        // Skema `users` aktual memakai `id`, `name`, `role`, dan `is_active`.
        // Kolom tetap dicek agar endpoint tidak error bila skema berbeda.
        $columns = Schema::getColumnListing('users');
        $activeColumn = in_array('is_active', $columns, true) ? 'is_active' : null;
        $nameColumn = in_array('name', $columns, true)
            ? 'name'
            : (in_array('nama', $columns, true) ? 'nama' : 'id');
        $emailColumn = in_array('email', $columns, true) ? 'email' : null;
        $roleColumn = in_array('role', $columns, true) ? 'role' : null;

        // Daftar role HARUS berasal dari tabel users (bukan hardcode).
        // Tidak difilter aktif agar chip role tetap muncul walau user terkait nonaktif.
        $availableRoles = $roleColumn === null
            ? collect()
            : User::query()
                ->whereNotNull($roleColumn)
                ->where($roleColumn, '!=', '')
                ->distinct()
                ->orderBy($roleColumn)
                ->pluck($roleColumn)
                ->map(fn ($role): string => $this->roleValue($role))
                ->filter(fn (string $role): bool => $role !== '')
                ->unique()
                ->values();

        $query = User::query()
            ->when($activeColumn !== null, fn ($q) => $q->where(function ($active) use ($activeColumn): void {
                // `NULL` diperlakukan sebagai belum ditandai nonaktif agar data lama tetap tampil.
                $active->where($activeColumn, true)->orWhereNull($activeColumn);
            }))
            ->with(['payrolls' => fn ($q) => $q->where('periode_bulan', $bulan)->where('periode_tahun', $tahun)]);

        $role = trim((string) ($data['role'] ?? ''));
        if ($roleColumn !== null && $role !== '' && ! in_array(strtoupper($role), ['SEMUA', 'ALL'], true)) {
            $query->whereRaw('UPPER('.$roleColumn.') = ?', [strtoupper($role)]);
        }
        if (! empty($data['search'])) {
            $search = $data['search'];
            $query->where(function ($q) use ($search, $nameColumn, $emailColumn): void {
                $q->where($nameColumn, 'like', "%{$search}%");
                if ($emailColumn !== null) {
                    $q->orWhere($emailColumn, 'like', "%{$search}%");
                }
            });
        }

        $select = array_values(array_intersect(
            ['id', 'name', 'nama', 'email', 'phone', 'role'],
            $columns,
        ));
        if (! in_array('id', $select, true)) {
            $select = ['*'];
        }

        $employees = $query->orderBy($nameColumn)->get($select);
        $result = $employees->map(function (User $user) use ($bulan, $tahun): array {
            $roleValue = $this->roleValue($user->getAttribute('role'));
            $isGudang = $roleValue === 'GUDANG';
            $payroll = $user->payrolls->first();
            $details = $isGudang
                ? $this->payroll->rincianInsentif((int) $user->getKey(), $bulan, $tahun)
                : ['jumlah_pengantaran' => 0, 'total_insentif' => 0.0];
            $jumlah = (int) ($details['jumlah_pengantaran'] ?? 0);
            $incentive = (float) ($details['total_insentif'] ?? 0);
            $name = (string) ($user->getAttribute('name') ?? $user->getAttribute('nama') ?? '');

            return [
                'id' => (int) $user->getKey(),
                'name' => $name,
                // Alias untuk kompatibilitas parser klien lama.
                'nama' => $name,
                'email' => $user->getAttribute('email'),
                'phone' => $user->getAttribute('phone'),
                'role' => $roleValue,
                'gaji_pokok' => (float) ($payroll?->gaji_pokok ?? 0),
                'jumlah_aktivitas' => $jumlah,
                'jumlah_pengantaran' => $jumlah,
                'total_insentif' => $incentive,
                'payroll' => $payroll ? new PayrollResource($payroll->load('user:id,name,email,role')) : null,
                'status_penggajian' => $payroll?->status?->value ?? 'BELUM_DIPROSES',
            ];
        })->values();

        return ApiResponse::success([
            'available_roles' => $availableRoles,
            'data' => $result,
            'karyawan' => $result,
            // Alias agar klien yang memakai key `users` tetap kompatibel.
            'users' => $result,
        ], 'Daftar karyawan payroll.');
    }

    public function generate(GeneratePayrollRequest $request): JsonResponse
    {
        $data = $request->validated();

        // Validasi ulang role dari database: insentif hanya untuk GUDANG.
        // Nilai `total_insentif` dari klien hanya dipakai sebagai override manual jika dikirim eksplisit untuk GUDANG.
        $user = User::find((int) $data['user_id']);
        $isGudang = $this->roleValue($user?->getAttribute('role')) === 'GUDANG';
        $manualIncentive = ($isGudang && isset($data['total_insentif']))
            ? (float) $data['total_insentif']
            : null;

        $slip = $this->payroll->generateMonthlyPayroll(
            (int) $data['user_id'],
            (int) $data['periode_bulan'],
            (int) $data['periode_tahun'],
            (float) $data['gaji_pokok'],
            (float) ($data['total_potongan'] ?? 0),
            $data['catatan'] ?? null,
            $manualIncentive,
        );

        return ApiResponse::success(new PayrollResource($slip), 'Pengajuan slip gaji berhasil dikirim ke Owner untuk persetujuan.', 201);
    }

    public function approve(Payroll $payroll): JsonResponse
    {
        $hasil = $this->payroll->approveByOwner($payroll, (int) auth()->id());

        return ApiResponse::success(
            new PayrollResource($hasil),
            'Penggajian berhasil disetujui Owner.',
        );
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
        $user = User::findOrFail((int) $data['user_id']);
        $details = $this->roleValue($user->getAttribute('role')) === 'GUDANG'
            ? $this->payroll->rincianInsentif((int) $data['user_id'], (int) $data['bulan'], (int) $data['tahun'])
            : ['jumlah_trip' => 0, 'jumlah_pengantaran' => 0, 'total_insentif' => 0.0, 'riwayat_delivery' => []];
        return ApiResponse::success([
            'user_id' => (int) $data['user_id'],
            'role' => $this->roleValue($user->getAttribute('role')),
            'jumlah_trip' => (int) ($details['jumlah_trip'] ?? $details['jumlah_pengantaran'] ?? 0),
            'jumlah_pengantaran' => (int) ($details['jumlah_pengantaran'] ?? 0),
            'total_insentif' => (float) ($details['total_insentif'] ?? 0),
            'riwayat_delivery' => $details['riwayat_delivery'] ?? [],
        ], 'Pratinjau insentif pengiriman.');
    }

    public function getTarifInsentif(): JsonResponse
    {
        $tarif = (float) (
            $this->pengaturan->ambil('insentif_driver_per_antar')
            ?: $this->pengaturan->ambil('insentif_gudang_per_aktivitas')
            ?? config('erp.payroll.insentif_per_pengiriman', 0)
        );

        return ApiResponse::success([
            'tarif_per_pengantaran' => max(0.0, $tarif),
        ], 'Tarif insentif pengiriman.');
    }

    public function updateTarifInsentif(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tarif_per_pengantaran' => ['required', 'numeric', 'min:0'],
        ]);
        $tarif = (string) round((float) $validated['tarif_per_pengantaran'], 2);

        $this->pengaturan->simpan([
            'insentif_driver_per_antar' => $tarif,
            'insentif_gudang_per_aktivitas' => $tarif,
        ], (int) auth()->id());

        return ApiResponse::success([
            'tarif_per_pengantaran' => (float) $tarif,
        ], 'Tarif insentif pengiriman berhasil diperbarui.');
    }

    /**
     * Normalisasi nilai role (string atau backed enum) menjadi teks uppercase.
     */
    private function roleValue(mixed $role): string
    {
        if ($role instanceof \BackedEnum) {
            return strtoupper((string) $role->value);
        }

        if (is_object($role) && property_exists($role, 'value')) {
            return strtoupper((string) $role->value);
        }

        return strtoupper(trim((string) $role));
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
