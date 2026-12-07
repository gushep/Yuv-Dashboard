<?php

namespace App\Http\Requests;

use App\Services\TaskBoardMover;
use App\TaskBoard;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Mover várias tasks para outro quadro com o mapeamento dos campos de opção ({campo: {valor na origem: valor no
 * destino}}), inclusive colunas personalizadas com opções (`custom:<chave na origem>`). O valor de destino precisa existir nas opções do quadro; vazio limpa o campo e repetir o valor de origem o
 * mantém como está. A permissão é conferida task a task no TaskBoardMover (as sem permissão são puladas).
 */
class MoveTasksRequest extends FormRequest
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
            'ids' => ['required', 'array', 'min:1', 'max:'.TaskBoardMover::MAX_TASKS],
            'ids.*' => ['integer', 'distinct'],
            'to' => ['required', Rule::enum(TaskBoard::class)],
            'mapping' => ['sometimes', 'array'],
            'mapping.*' => ['array'],
            'keep_unmapped' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Campos do mapeamento e valores de destino conferidos contra as opções do quadro.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $board = TaskBoard::tryFrom((string) $this->input('to'));
                if ($board === null || $validator->errors()->isNotEmpty()) {
                    return;
                }
                $mover = app(TaskBoardMover::class);
                foreach ((array) $this->input('mapping', []) as $field => $pairs) {
                    $field = (string) $field;
                    if (! $mover->mappable($field)) {
                        $validator->errors()->add('mapping', "Campo \"{$field}\" não tem opções por quadro.");

                        continue;
                    }
                    foreach ((array) $pairs as $from => $to) {
                        if ($to !== null && ! is_string($to)) {
                            $validator->errors()->add("mapping.{$field}", 'Valor de destino inválido.');
                        } elseif (is_string($to) && mb_strlen($to) > 80) {
                            $validator->errors()->add("mapping.{$field}", 'O valor de destino deve ter no máximo 80 caracteres.');
                        } elseif ($to !== null && $to !== '' && $to !== (string) $from && ! $mover->allowsTarget($field, $board, $to)) {
                            $label = TaskBoardMover::FIELD_LABELS[$field] ?? 'O valor';
                            $validator->errors()->add("mapping.{$field}", "{$label} \"{$to}\" não existe no quadro {$board->label()}.");
                        }
                    }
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
            'ids.required' => 'Escolha as tasks.',
            'ids.max' => 'Mova no máximo '.TaskBoardMover::MAX_TASKS.' tasks por vez.',
            'ids.*.distinct' => 'Task repetida na seleção.',
            'to.required' => 'Escolha o quadro de destino.',
            'to.enum' => 'Quadro inválido.',
        ];
    }

    /**
     * Mapeamento normalizado: campo => [origem => destino], com vazio = limpar.
     *
     * @return array<string, array<string, ?string>>
     */
    public function mapping(): array
    {
        $mapping = [];
        foreach ((array) $this->validated('mapping', []) as $field => $pairs) {
            foreach ((array) $pairs as $from => $to) {
                $mapping[$field][(string) $from] = $to === null || $to === '' ? '' : (string) $to;
            }
        }

        return $mapping;
    }
}
