<?php

namespace App\Http\Requests;

use App\Models\TahunAjaran;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTahunAjaranRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->role === 'admin';
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'tahun' => [
                'required', 'string', 'regex:/^\d{4}\/\d{4}$/',
                Rule::unique(TahunAjaran::class, 'tahun')->where(fn (Builder $query): Builder => $query->where('semester', $this->input('semester'))),
            ],
            'semester' => ['required', Rule::in(['Ganjil', 'Genap'])],
            'aktif' => ['boolean'],
            'mulai_pada' => ['required', 'date_format:Y-m-d'],
            'berakhir_pada' => ['required', 'date_format:Y-m-d', 'after_or_equal:mulai_pada'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'tahun.required' => 'Tahun ajaran wajib diisi.',
            'tahun.regex' => 'Format tahun ajaran harus seperti 2025/2026.',
            'tahun.unique' => 'Tahun ajaran dan semester tersebut sudah digunakan.',
            'semester.required' => 'Semester wajib dipilih.',
            'semester.in' => 'Semester harus Ganjil atau Genap.',
            'aktif.boolean' => 'Status aktif tidak valid.',
            'mulai_pada.required' => 'Tanggal mulai periode wajib diisi berdasarkan kalender akademik resmi.',
            'mulai_pada.date_format' => 'Tanggal mulai periode harus menggunakan format YYYY-MM-DD.',
            'berakhir_pada.required' => 'Tanggal berakhir periode wajib diisi berdasarkan kalender akademik resmi.',
            'berakhir_pada.date_format' => 'Tanggal berakhir periode harus menggunakan format YYYY-MM-DD.',
            'berakhir_pada.after_or_equal' => 'Tanggal berakhir periode tidak boleh mendahului tanggal mulai.',
        ];
    }
}
