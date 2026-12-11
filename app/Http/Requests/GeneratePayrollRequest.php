<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validasi pembuatan draf slip gaji karyawan/driver.
 */
class GeneratePayrollRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'periode_bulan' => ['required', 'integer', 'between:1,12'],
            'periode_tahun' => ['required', 'integer', 'min:2000', 'max:2100'],
            'gaji_pokok' => ['required', 'numeric', 'min:0'],
            'total_potongan' => ['nullable', 'numeric', 'min:0'],
            'total_insentif' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'catatan' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'user_id.required' => 'Karyawan wajib dipilih.',
            'user_id.exists' => 'Karyawan tidak ditemukan.',
            'periode_bulan.required' => 'Periode bulan wajib diisi.',
            'periode_bulan.between' => 'Periode bulan harus antara 1 sampai 12.',
            'periode_tahun.required' => 'Periode tahun wajib diisi.',
            'periode_tahun.min' => 'Periode tahun tidak valid.',
            'gaji_pokok.required' => 'Gaji pokok wajib diisi.',
            'gaji_pokok.numeric' => 'Gaji pokok harus berupa angka.',
            'gaji_pokok.min' => 'Gaji pokok tidak boleh negatif.',
            'total_potongan.numeric' => 'Total potongan harus berupa angka.',
            'total_potongan.min' => 'Total potongan tidak boleh negatif.',
            'catatan.max' => 'Catatan maksimal 1000 karakter.',
        ];
    }
}
