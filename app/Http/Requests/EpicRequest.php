<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Criação e edição de épicos: nome obrigatório e período opcional (sem datas, o épico fica fora da linha do tempo).
 */
class EpicRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:20000'],
            'status' => ['nullable', 'string', 'max:80'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'required' => 'Informe :attribute.',
            'date_format' => 'Informe :attribute no formato AAAA-MM-DD.',
            'ends_on.after_or_equal' => 'A data de fim deve ser igual ou posterior à de início.',
            'max' => ':Attribute deve ter no máximo :max caracteres.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['name' => 'o nome', 'description' => 'a descrição', 'status' => 'o status', 'starts_on' => 'a data de início', 'ends_on' => 'a data de fim'];
    }
}
