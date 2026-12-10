<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AssignPengirimanRequest extends FormRequest
{
    public function authorize(): bool { return true; }
    public function rules(): array
    {
        return [
            // Opsional: bila kosong, pengiriman diambil sendiri oleh pengguna login (GUDANG).
            'driver_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'insentif_driver' => ['sometimes', 'numeric', 'min:0'],
        ];
    }
}
