<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CloseRiwayatWaliKelasRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'admin';
    }

    public function rules(): array
    {
        return [
            'berakhir_pada' => ['required', 'date_format:Y-m-d'],
            'alasan' => ['required', 'string', 'min:3', 'max:2000'],
            'referensi_bukti' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }
}
