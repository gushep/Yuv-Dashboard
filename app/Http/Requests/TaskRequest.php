<?php

namespace App\Http\Requests;

use App\Models\Task;
use App\Models\TaskFieldOption;
use App\Services\BoardColumns;
use App\TaskBoard;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Criação e edição parcial de uma task. Status, tipo, prioridade e planejada são conferidos contra as opções do campo
 * no quadro (TaskFieldOption); campo sem opções cadastradas aceita texto livre. A permissão de escrita vem da rota. As
 * regras e a conferência das opções também valem para o MCP (TaskService::validate).
 */
class TaskRequest extends FormRequest
{
    /** Campos com opções configuráveis e o nome mostrado nas mensagens. */
    protected const OPTION_FIELDS = ['status' => 'O status', 'type' => 'O tipo', 'priority' => 'A prioridade', 'planned' => 'A opção de planejada'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return self::rulesFor($this->editedTask());
    }

    /**
     * Regras da criação (sem task) ou da edição parcial da task informada. Também usadas pelo MCP (TaskService).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public static function rulesFor(?Task $task): array
    {
        $presence = $task ? 'sometimes' : 'required';

        return [
            'board' => [$presence, Rule::enum(TaskBoard::class)],
            'name' => [$presence, 'string', 'max:500'],
            'status' => ['sometimes', 'nullable', 'string', 'max:80'],
            'type' => ['sometimes', 'nullable', 'string', 'max:80'],
            'priority' => ['sometimes', 'nullable', 'string', 'max:80'],
            'planned' => ['sometimes', 'nullable', 'string', 'max:80'],
            'estimate_hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999'],
            'real_hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999'],
            'remaining_hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999'],
            'impediment' => ['sometimes', 'nullable', 'string', 'max:255'],
            'module' => ['sometimes', 'nullable', 'string', 'max:255'],
            'production_bug' => ['sometimes', 'boolean'],
            'rework' => ['sometimes', 'boolean'],
            'new_feature' => ['sometimes', 'boolean'],
            'client' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'requirements' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'starts_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'completed_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'epic_id' => ['sometimes', 'nullable', 'integer', Rule::exists('epics', 'id')],
            'demand_id' => ['sometimes', 'nullable', 'integer', Rule::exists('tasks', 'id')->whereNull('deleted_at'), Rule::notIn(array_filter([$task?->id]))],
            'position' => ['sometimes', 'integer', 'min:0', 'max:4000000000'],
            'assignees' => ['sometimes', 'array'],
            'assignees.*' => ['integer', 'distinct', Rule::exists('users', 'id')],
            'sprints' => ['sometimes', 'array'],
            'sprints.*' => ['integer', 'distinct', Rule::exists('sprints', 'id')],
            'custom' => ['sometimes', 'nullable', 'array'],
        ];
    }

    /**
     * Confere as opções no quadro de destino. Na troca de quadro sem status informado, o status atual também precisa
     * existir no novo quadro: senão a pessoa escolhe um status de lá.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach (self::optionErrors($this->targetBoard(), $this->all(), $this->editedTask()) as $field => $message) {
                    if (! $validator->errors()->has($field)) {
                        $validator->errors()->add($field, $message);
                    }
                }
            },
        ];
    }

    /**
     * Erros de opção no quadro de destino, por campo: cada campo de opção informado precisa existir no quadro e, na
     * troca de quadro sem status informado, o status atual também. Os valores das colunas personalizadas (`custom`)
     * são conferidos pelo tipo de cada coluna do quadro (BoardColumns::errors).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    public static function optionErrors(?TaskBoard $board, array $input, ?Task $task): array
    {
        if ($board === null) {
            return [];
        }
        $errors = array_key_exists('custom', $input) ? app(BoardColumns::class)->errors($board, $input['custom']) : [];
        foreach (self::OPTION_FIELDS as $field => $label) {
            if (! array_key_exists($field, $input)) {
                continue;
            }
            $value = $input[$field];
            if (! is_string($value) && $value !== null) {
                continue;
            }
            if (! TaskFieldOption::allows($field, $board, $value)) {
                $errors[$field] = "{$label} \"{$value}\" não existe no quadro {$board->label()}.";
            }
        }
        if ($task && ! array_key_exists('status', $input) && $board !== $task->board && ! TaskFieldOption::allows('status', $board, $task->status)) {
            $errors['status'] = "O status \"{$task->status}\" não existe no quadro {$board->label()}. Escolha um status de lá.";
        }

        return $errors;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'required' => 'Informe :attribute.',
            'max' => ':Attribute deve ter no máximo :max caracteres.',
            'board.enum' => 'Quadro inválido.',
            'estimate_hours.max' => 'O tempo estimado deve ser de no máximo :max horas.',
            'real_hours.max' => 'O tempo real deve ser de no máximo :max horas.',
            'remaining_hours.max' => 'O esforço restante deve ser de no máximo :max horas.',
            'numeric' => ':Attribute deve ser um número.',
            'min' => ':Attribute não pode ser negativo.',
            'date_format' => ':Attribute deve estar no formato AAAA-MM-DD.',
            'exists' => ':Attribute não existe.',
            'assignees.*.exists' => 'Responsável não encontrado.',
            'sprints.*.exists' => 'Sprint não encontrada.',
            'demand_id.not_in' => 'A task não pode ser a própria demanda.',
            'distinct' => 'Item repetido na seleção.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'board' => 'o quadro', 'name' => 'o nome', 'status' => 'o status', 'type' => 'o tipo', 'priority' => 'a prioridade',
            'planned' => 'a opção de planejada', 'estimate_hours' => 'o tempo estimado', 'real_hours' => 'o tempo real',
            'remaining_hours' => 'o esforço restante', 'impediment' => 'o impedimento', 'module' => 'o módulo',
            'client' => 'o cliente', 'description' => 'a descrição', 'requirements' => 'os requisitos', 'starts_on' => 'a data de início',
            'completed_on' => 'a data de conclusão', 'epic_id' => 'o épico', 'demand_id' => 'a demanda', 'position' => 'a posição',
        ];
    }

    /** Quadro em que a task vai ficar: o informado, ou o atual na edição. */
    protected function targetBoard(): ?TaskBoard
    {
        if ($this->has('board')) {
            return TaskBoard::tryFrom((string) $this->input('board'));
        }

        return $this->editedTask()?->board;
    }

    protected function editedTask(): ?Task
    {
        $task = $this->route('task');

        return $task instanceof Task ? $task : null;
    }
}
