<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveMapelDeskripsiRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->role === 'guru' && $this->user()->guru()->exists();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'deskripsi_akhir' => ['required', 'string', 'min:20', 'max:2000'],
            'aksi' => ['required', Rule::in(['simpan_draf', 'kirim'])],
            'legacy_diperiksa' => ['sometimes', 'accepted'],
        ];
    }
}
