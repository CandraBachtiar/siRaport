<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CorrectRiwayatWaliKelasRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'admin';
    }

    public function rules(): array
    {
        return [
            'guru_id' => ['required', 'integer', 'exists:guru,id'],
            'mulai_pada' => ['required', 'date_format:Y-m-d'],
            'berakhir_pada' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:mulai_pada'],
            'alasan' => ['required', 'string', 'min:3', 'max:2000'],
            'referensi_bukti' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }
}
