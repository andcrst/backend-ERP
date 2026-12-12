<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Models\PengeluaranOperasional;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PengeluaranOperasionalController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = PengeluaranOperasional::query()
            ->with('pencatat:id,name')
            ->when($request->filled('dari'), fn ($q) => $q->whereDate('tanggal', '>=', $request->query('dari')))
            ->when($request->filled('sampai'), fn ($q) => $q->whereDate('tanggal', '<=', $request->query('sampai')))
            ->when($request->filled('bulan') && $request->filled('tahun'), function ($q) use ($request): void {
                $q->whereMonth('tanggal', (int) $request->query('bulan'))
                    ->whereYear('tanggal', (int) $request->query('tahun'));
            })
            ->when($request->filled('kategori'), fn ($q) => $q->where('kategori', $request->query('kategori')));

        $totalNominal = (float) (clone $query)->sum('nominal');
        $items = $query
            ->orderByDesc('tanggal')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (PengeluaranOperasional $item) => $this->serialize($item))
            ->values();

        return ApiResponse::success([
            'items' => $items,
            'total_nominal' => $totalNominal,
            'jumlah' => $items->count(),
        ], 'Daftar pengeluaran operasional.');
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tanggal' => ['nullable', 'date'],
            'kategori' => ['required', 'string', 'max:50'],
            'deskripsi' => ['required', 'string', 'max:200'],
            'keterangan' => ['nullable', 'string', 'max:1000'],
            'nominal' => ['required', 'numeric', 'min:1'],
            'metode_pembayaran' => ['nullable', 'string', 'max:30'],
        ]);

        $expense = PengeluaranOperasional::create([
            'tanggal' => $validated['tanggal'] ?? now()->toDateString(),
            'kategori' => $validated['kategori'],
            'deskripsi' => $validated['deskripsi'],
            'keterangan' => $validated['keterangan'] ?? null,
            'nominal' => $validated['nominal'],
            'metode_pembayaran' => $validated['metode_pembayaran'] ?? 'TUNAI',
            'dicatat_oleh' => $request->user()?->id,
        ]);

        $expense->load('pencatat:id,name');

        return ApiResponse::success(
            $this->serialize($expense),
            'Pengeluaran operasional berhasil dicatat.',
            201,
        );
    }

    public function update(Request $request, PengeluaranOperasional $pengeluaran): JsonResponse
    {
        $validated = $request->validate([
            'tanggal' => ['sometimes', 'date'],
            'kategori' => ['sometimes', 'string', 'max:50'],
            'deskripsi' => ['sometimes', 'string', 'max:200'],
            'keterangan' => ['nullable', 'string', 'max:1000'],
            'nominal' => ['sometimes', 'numeric', 'min:1'],
            'metode_pembayaran' => ['sometimes', 'string', 'max:30'],
        ]);

        $pengeluaran->fill($validated)->save();
        $pengeluaran->load('pencatat:id,name');

        return ApiResponse::success(
            $this->serialize($pengeluaran),
            'Pengeluaran operasional berhasil diperbarui.',
        );
    }

    public function destroy(PengeluaranOperasional $pengeluaran): JsonResponse
    {
        $pengeluaran->delete();

        return ApiResponse::success(null, 'Pengeluaran operasional berhasil dihapus.');
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(PengeluaranOperasional $item): array
    {
        return [
            'id' => $item->id,
            'tanggal' => $item->tanggal?->toDateString(),
            'kategori' => $item->kategori,
            'deskripsi' => $item->deskripsi,
            'keterangan' => $item->keterangan,
            'nominal' => (float) $item->nominal,
            'metode_pembayaran' => $item->metode_pembayaran,
            'dicatat_oleh' => $item->dicatat_oleh,
            'pencatat' => $item->pencatat ? [
                'id' => $item->pencatat->id,
                'name' => $item->pencatat->name,
            ] : null,
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }
}
