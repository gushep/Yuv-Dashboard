<?php

namespace App\Http\Requests;

use App\Models\Sprint;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Criação e edição de sprints: número único (sem número, vale o próximo da sequência), período com início e fim e
 * sem cruzar o período de outra sprint.
 */
class SprintRequest extends FormRequest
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
            'number' => ['nullable', 'integer', 'min:1', 'max:999999', Rule::unique(Sprint::class)->ignore($this->editedSprint())],
            'name' => ['nullable', 'string', 'max:255'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
        ];
    }

    /**
     * Duas sprints não podem dividir o mesmo dia: a sprint atual é a que contém hoje.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['starts_on', 'ends_on'])) {
                    return;
                }
                $overlapping = Sprint::query()
                    ->overlapping($this->string('starts_on')->value(), $this->string('ends_on')->value())
                    ->when($this->editedSprint(), fn ($query, Sprint $sprint) => $query->whereKeyNot($sprint->getKey()))
                    ->orderBy('number')
                    ->first();
                if ($overlapping) {
                    $validator->errors()->add('starts_on', "O período cruza com o da {$overlapping->name} ({$overlapping->starts_on?->format('d/m/Y')} a {$overlapping->ends_on?->format('d/m/Y')}).");
                }
            },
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
            'number.unique' => 'Já existe uma sprint com este número.',
            'integer' => 'Informe um número inteiro.',
            'min' => ':Attribute deve ser pelo menos :min.',
            'max' => ':Attribute deve ter no máximo :max.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['number' => 'o número', 'name' => 'o nome', 'starts_on' => 'a data de início', 'ends_on' => 'a data de fim'];
    }

    private function editedSprint(): ?Sprint
    {
        return $this->route('sprint');
    }
}
