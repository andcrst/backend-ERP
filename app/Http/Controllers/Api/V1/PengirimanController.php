<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\AssignPengirimanRequest;
use App\Http\Requests\StorePengirimanPodRequest;
use App\Models\DetailTransaksi;
use App\Models\Pengiriman;
use App\Services\AuditService;
use App\Services\FcmNotificationService;
use App\Services\PengaturanService;
use App\Services\PenjualanService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PengirimanController extends Controller
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly PenjualanService $penjualan,
        private readonly PengaturanService $pengaturan,
        private readonly FcmNotificationService $fcm,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $rows = Pengiriman::query()->with([
                'transaksi.detail.produk:id_produk,kode_sku,nama_produk,satuan',
                'transaksi.detail_transaksi.produk:id_produk,kode_sku,nama_produk,satuan',
                'transaksi.pelanggan',
                'driver:id,name,role',
                'verifikator:id,name,role',
            ])
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($request->has('is_verified'), fn ($q) => $q->where('is_verified', $request->boolean('is_verified')))
            ->when($request->query('driver_id'), fn ($q, $v) => $q->where('driver_id', $v))
            ->when($request->query('search'), function ($q, $v): void {
                $like = '%'.trim($v).'%';
                $q->where(fn ($query) => $query->where('nomor_pengiriman', 'like', $like)->orWhereHas('transaksi', fn ($t) => $t->where('nomor_struk', 'like', $like)));
            })->orderByDesc('id_pengiriman')->paginate(min((int) $request->query('per_page', 20), 100));
        return ApiResponse::paginated($rows, 'Daftar pengiriman.');
    }

    public function driverQueue(Request $request): JsonResponse
    {
        $rows = Pengiriman::query()->with([
                'transaksi.detail.produk:id_produk,kode_sku,nama_produk,satuan',
                'transaksi.detail_transaksi.produk:id_produk,kode_sku,nama_produk,satuan',
                'transaksi.pelanggan',
                'driver:id,name,role',
            ])
            ->where('driver_id', auth()->id())->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->orderBy('id_pengiriman')->paginate(min((int) $request->query('per_page', 20), 100));
        return ApiResponse::paginated($rows, 'Daftar tugas pengiriman Anda.');
    }

    public function assign(AssignPengirimanRequest $request, int $id): JsonResponse
    {
        $delivery = Pengiriman::query()->findOrFail($id);

        // Bila driver_id tidak dikirim, pengguna GUDANG yang login mengambil sendiri.
        $driverId = $request->validated('driver_id') ?? auth()->id();
        $driver = \App\Models\User::query()->findOrFail($driverId);

        $role = strtoupper((string) ($driver->role?->value ?? $driver->role));
        if ($role !== 'GUDANG') {
            return ApiResponse::error(
                'Pengguna harus memiliki role GUDANG.',
                'VALIDATION_ERROR',
                422,
                ['driver_id' => ['Role harus GUDANG.']],
            );
        }

        if ($delivery->driver_id !== null) {
            return ApiResponse::error('Pengiriman ini sudah diambil oleh petugas lain.', 'VALIDATION_ERROR', 422);
        }

        if ($delivery->status !== 'MENUNGGU_KURIR') {
            return ApiResponse::error('Pengiriman tidak lagi menunggu kurir.', 'VALIDATION_ERROR', 422);
        }

        $userRole = strtoupper((string) (auth()->user()?->role?->value ?? auth()->user()?->role));
        $canOverrideInsentif = in_array($userRole, ['OWNER', 'FINANCE'], true);
        $defaultInsentif = max(0.0, (float) $this->pengaturan->ambil('insentif_driver_per_antar'));
        $insentif = $canOverrideInsentif && $request->validated('insentif_driver') !== null
            ? (float) $request->validated('insentif_driver')
            : $defaultInsentif;

        $before = ['driver_id' => $delivery->driver_id, 'insentif_driver' => (float) $delivery->insentif_driver];
        $delivery->forceFill([
            'driver_id' => $driver->id,
            'assigned_by' => auth()->id(),
            'insentif_driver' => $insentif,
        ])->save();
        $this->audit->catat('PENGIRIMAN_ASSIGN', $delivery, $before, ['driver_id' => $driver->id, 'insentif_driver' => (float) $delivery->insentif_driver]);
        return ApiResponse::success($delivery->load('driver:id,name,role'), 'Kurir berhasil ditugaskan.');
    }

    public function berangkat(int $id): JsonResponse
    {
        $delivery = Pengiriman::query()->findOrFail($id);
        if ((int) $delivery->driver_id !== (int) auth()->id()) return ApiResponse::error('Pengiriman ini bukan tugas Anda.', 'FORBIDDEN', 403);
        if ($delivery->status !== 'MENUNGGU_KURIR') return ApiResponse::error('Status pengiriman tidak valid untuk berangkat.', 'VALIDATION_ERROR', 422);
        $delivery->forceFill(['status' => 'DALAM_PERJALANAN', 'waktu_berangkat' => now()])->save();
        return ApiResponse::success($delivery, 'Pengiriman dimulai.');
    }

    public function pod(StorePengirimanPodRequest $request, int $id): JsonResponse
    {
        $delivery = Pengiriman::query()->with('transaksi.detail')->findOrFail($id);
        if ((int) $delivery->driver_id !== (int) auth()->id()) return ApiResponse::error('Pengiriman ini bukan tugas Anda.', 'FORBIDDEN', 403);
        if ($delivery->status !== 'DALAM_PERJALANAN') return ApiResponse::error('Pengiriman harus berstatus DALAM_PERJALANAN.', 'VALIDATION_ERROR', 422);
        $signature = $request->validated('ttd_penerima');
        if (is_string($signature) && str_starts_with($signature, 'data:image/')) {
            if (! preg_match('#^data:image/(png|jpeg);base64,([A-Za-z0-9+/=]+)$#', $signature, $m)) throw ValidationException::withMessages(['ttd_penerima' => ['Tanda tangan harus berupa PNG/JPEG base64.']]);
            $bytes = base64_decode($m[2], true);
            if ($bytes === false) throw ValidationException::withMessages(['ttd_penerima' => ['Tanda tangan base64 tidak valid.']]);
            $signaturePath = 'pod/'.uniqid('signature_', true).'.'.($m[1] === 'jpeg' ? 'jpg' : 'png');
            Storage::disk('public')->put($signaturePath, $bytes);
        } elseif ($signature instanceof \Illuminate\Http\UploadedFile && $signature->isValid() && in_array($signature->getMimeType(), ['image/png', 'image/jpeg'], true)) {
            $signaturePath = $signature->store('pod', 'public');
        } else {
            throw ValidationException::withMessages(['ttd_penerima' => ['Tanda tangan wajib berupa file PNG/JPEG atau base64 yang valid.']]);
        }
        $photoPath = $request->file('foto_pod')->store('pod', 'public');
        DB::transaction(function () use ($delivery, $photoPath, $signaturePath, $request): void {
            $before = ['status' => $delivery->status];
            foreach ($delivery->transaksi->detail as $item) {
                if ($item->status_barang === 'MENUNGGU_DIANTAR' || $item->status_barang === 'GAGAL_DIANTAR') {
                    $this->penjualan->ubahStatusBarang($delivery->transaksi, $item, \App\Enums\StatusBarang::SudahDiantar, (int) auth()->id(), $request->validated('catatan'));
                }
            }
            $delivery->forceFill(['foto_pod' => $photoPath, 'ttd_penerima' => $signaturePath, 'catatan' => $request->validated('catatan'), 'status' => 'DELIVERED', 'waktu_selesai' => now()])->save();
            $this->audit->catat('PENGIRIMAN_POD', $delivery, $before, ['status' => 'DELIVERED', 'foto_pod' => $photoPath, 'ttd_penerima' => $signaturePath]);
            $deliveryId = (string) $delivery->id_pengiriman;
            $nomorPengiriman = $delivery->nomor_pengiriman ?? "#{$deliveryId}";
            DB::afterCommit(function () use ($deliveryId, $nomorPengiriman): void {
                $this->fcm->sendToRole(
                    UserRole::Finance,
                    'POD Pengiriman Selesai',
                    "Pengiriman {$nomorPengiriman} telah selesai diantar dan siap diverifikasi.",
                    [
                        'type' => 'delivery_verify',
                        'reference_id' => $deliveryId,
                        'target_route' => '/finance',
                    ],
                );
            });
        });
        return ApiResponse::success($delivery->refresh(), 'Bukti pengiriman berhasil disimpan.');
    }

    public function verify(int $id): JsonResponse
    {
        $delivery = Pengiriman::query()->findOrFail($id);
        if ($delivery->status !== 'DELIVERED') {
            return ApiResponse::error('Pengiriman harus berstatus DELIVERED sebelum diverifikasi.', 'VALIDATION_ERROR', 422);
        }
        if ($delivery->is_verified) {
            return ApiResponse::error('Pengiriman ini sudah diverifikasi sebelumnya.', 'VALIDATION_ERROR', 422);
        }

        DB::transaction(function () use ($delivery): void {
            $before = [
                'is_verified' => (bool) $delivery->is_verified,
                'verified_by' => $delivery->verified_by,
                'verified_at' => $delivery->verified_at?->toIso8601String(),
            ];
            $delivery->forceFill([
                'is_verified' => true,
                'verified_by' => auth()->id(),
                'verified_at' => now(),
            ])->save();
            $this->audit->catat('PENGIRIMAN_VERIFY', $delivery, $before, [
                'is_verified' => true,
                'verified_by' => auth()->id(),
                'verified_at' => $delivery->verified_at?->toIso8601String(),
            ]);
        });

        return ApiResponse::success(
            $delivery->refresh()->load(['driver:id,name,role', 'verifikator:id,name,role']),
            'Pengiriman berhasil diverifikasi.'
        );
    }
}
