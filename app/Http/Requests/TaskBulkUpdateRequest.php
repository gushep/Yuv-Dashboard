<?php

namespace App\Http\Requests;

use App\Services\TaskBulkUpdater;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "Alterar campo" da seleção em massa da tela Tarefas: as tasks, o campo (chave da coluna na tela, fixa ou
 * `custom:<chave>`), o valor (nulo limpa o campo) e, nos campos de lista (responsáveis, sprints, etiquetas), se o valor
 * substitui, acrescenta ou tira itens. O valor é conferido task a task com as regras do PATCH (TaskBulkUpdater).
 */
class TaskBulkUpdateRequest extends FormRequest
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
            'ids' => ['required', 'array', 'min:1', 'max:'.TaskBulkUpdater::MAX_TASKS],
            'ids.*' => ['integer', 'distinct'],
            'field' => ['required', 'string', 'max:90', function (string $attribute, mixed $value, Closure $fail): void {
                if (! TaskBulkUpdater::supports((string) $value)) {
                    $fail('Este campo não pode ser alterado em massa.');
                }
            }],
            'value' => ['present', 'nullable'],
            'mode' => ['sometimes', Rule::in(TaskBulkUpdater::MODES)],
            'confirm_leave_sprint' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ids.required' => 'Escolha as tasks.',
            'ids.max' => 'Altere no máximo '.TaskBulkUpdater::MAX_TASKS.' tasks por vez.',
            'field.required' => 'Escolha o campo.',
            'value.present' => 'Informe o valor (ou limpe o campo).',
            'mode.in' => 'Modo inválido: use substituir, adicionar ou remover.',
        ];
    }
}
