<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePengirimanPodRequest extends FormRequest
{
    public function authorize(): bool { return true; }
    public function rules(): array
    {
        return ['foto_pod' => ['required', 'image', 'max:10240'], 'ttd_penerima' => ['required'], 'catatan' => ['nullable', 'string']];
    }
}
