<?php

namespace App\Http\Resources;

use App\Enums\UserRole;
use App\Models\Payroll;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Payroll
 *
 * @property array{jumlah_pengantaran:int, tarif_per_pengantaran:float, total_insentif:float}|null $komponen_insentif
 */
class PayrollResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $role = $this->whenLoaded('user', fn () => $this->user?->role);

        return [
            'id' => $this->id,
            'nomor_slip' => $this->nomor_slip,
            'user_id' => $this->user_id,
            'user' => $this->whenLoaded('user', fn () => $this->user === null
                ? null
                : [
                    'id' => $this->user->id,
                    'name' => $this->user->name,
                    'email' => $this->user->email,
                    'role' => $role instanceof UserRole ? $role->value : $role,
                ]),
            'periode_bulan' => (int) $this->periode_bulan,
            'periode_tahun' => (int) $this->periode_tahun,
            'gaji_pokok' => (float) $this->gaji_pokok,
            'total_insentif' => (float) $this->total_insentif,
            'total_potongan' => (float) $this->total_potongan,
            'gaji_bersih' => (float) $this->gaji_bersih,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'tanggal_dibayar' => $this->tanggal_dibayar?->toIso8601String(),
            'diproses_oleh' => $this->diproses_oleh,
            'diproses_oleh_user' => $this->whenLoaded('diprosesOleh', fn () => $this->diprosesOleh === null
                ? null
                : ['id' => $this->diprosesOleh->id, 'name' => $this->diprosesOleh->name]),
            'catatan' => $this->catatan,
            'komponen_insentif' => $this->when(
                isset($this->komponen_insentif),
                fn () => $this->komponen_insentif,
            ),
            'riwayat_delivery' => $this->when(isset($this->komponen_insentif), $this->komponen_insentif['riwayat_delivery'] ?? []),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
