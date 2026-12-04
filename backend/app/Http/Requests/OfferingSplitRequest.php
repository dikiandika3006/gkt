<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Pecah satu mutasi masuk menjadi beberapa mutasi sesuai baris rekap persembahan. */
class OfferingSplitRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'line_ids' => ['required', 'array', 'min:2', 'max:100'],
            'line_ids.*' => ['integer', 'distinct'],
        ];
    }

    public function messages(): array
    {
        return [
            'line_ids.required' => 'Pilih baris rekap untuk pecahan mutasi.',
            'line_ids.min' => 'Pilih minimal 2 baris rekap.',
            'line_ids.max' => 'Maksimal 100 baris rekap.',
            'line_ids.*.distinct' => 'Baris rekap tidak boleh dipilih dua kali.',
        ];
    }
}
