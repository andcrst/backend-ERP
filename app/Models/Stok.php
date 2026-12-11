<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['kode_sku', 'nama_produk', 'id_kategori', 'satuan', 'harga', 'harga_modal', 'kuantitas', 'stok_minimum'])]
class Stok extends Model
{
    use HasFactory;

    protected $table = 'stok';

    protected $primaryKey = 'id_produk';

    /**
     * `kuantitas` sengaja TIDAK dapat diubah lewat mass assignment biasa:
     * perubahan hanya lewat StokMutasiService (D-09/AR12). Kolom tetap
     * terdaftar di fillable agar seeder awal dapat mengisi stok awal.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'id_kategori' => 'integer',
            'harga' => 'integer',
            'harga_modal' => 'integer',
            'kuantitas' => 'integer',
            'kuantitas_dipesan' => 'integer',
            'stok_minimum' => 'integer',
        ];
    }

    /**
     * Apakah harga modal sudah diketahui — dasar perhitungan HPP (D-05=A).
     */
    public function punyaModal(): bool
    {
        return $this->harga_modal !== null;
    }

    /**
     * Stok yang benar-benar tersedia untuk dijual (fisik dikurangi yang sudah direservasi antar).
     */
    public function stokTersedia(): int
    {
        return max(0, (int) $this->kuantitas - (int) ($this->kuantitas_dipesan ?? 0));
    }

    /**
     * Apakah stok di bawah/di batas minimum.
     */
    public function menipis(): bool
    {
        return $this->kuantitas <= $this->stok_minimum;
    }

    /**
     * @return BelongsTo<Kategori, $this>
     */
    public function kategori(): BelongsTo
    {
        return $this->belongsTo(Kategori::class, 'id_kategori', 'id_kategori');
    }

    /**
     * @return HasMany<DetailTransaksi, $this>
     */
    public function detailTransaksi(): HasMany
    {
        return $this->hasMany(DetailTransaksi::class, 'id_produk', 'id_produk');
    }

    /**
     * @param  Builder<Stok>  $query
     */
    public function scopeByKategori(Builder $query, ?int $idKategori): void
    {
        if ($idKategori === null) {
            return;
        }

        $query->where('id_kategori', $idKategori);
    }

    /**
     * @param  Builder<Stok>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        if ($term === null || trim($term) === '') {
            return;
        }

        $like = '%'.trim($term).'%';

        $query->where(function (Builder $builder) use ($like): void {
            $builder->where('nama_produk', 'like', $like)
                ->orWhere('kode_sku', 'like', $like);
        });
    }

    /**
     * @param  Builder<Stok>  $query
     */
    public function scopeWithStock(Builder $query): void
    {
        $query->whereRaw('(kuantitas - COALESCE(kuantitas_dipesan, 0)) > 0');
    }
}
