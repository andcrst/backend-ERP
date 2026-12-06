<?php

namespace App\Http\Requests;

use App\Enums\KeputusanPengadaan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Keputusan Finance/Owner atas pengajuan pengadaan.
 */
class PutuskanPengadaanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! is_string($this->input('keputusan'))) {
            return;
        }

        $normalized = match (strtoupper(trim($this->input('keputusan')))) {
            'DISETUJUI' => KeputusanPengadaan::Setujui->value,
            'DITOLAK' => KeputusanPengadaan::Tolak->value,
            default => strtoupper(trim($this->input('keputusan'))),
        };

        $this->merge(['keputusan' => $normalized]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'keputusan' => ['required', Rule::in(KeputusanPengadaan::values())],
            'catatan' => ['nullable', 'string', 'max:1000'],
            'catatan_penolakan' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'keputusan.required' => 'Keputusan wajib dipilih.',
            'keputusan.in' => 'Keputusan tidak dikenal.',
            'catatan.max' => 'Catatan maksimal 1000 karakter.',
            'catatan_penolakan.max' => 'Catatan penolakan maksimal 1000 karakter.',
        ];
    }

    public function catatanKeputusan(): ?string
    {
        $catatanPenolakan = $this->validated('catatan_penolakan');

        if (is_string($catatanPenolakan) && trim($catatanPenolakan) !== '') {
            return $catatanPenolakan;
        }

        return $this->validated('catatan');
    }
}
