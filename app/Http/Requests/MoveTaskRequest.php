<?php

namespace App\Http\Requests;

use App\Models\BoardFieldMapping;
use App\TaskBoard;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Mover a task de quadro, opcionalmente já com o status no novo quadro. As opções são conferidas como na edição
 * (TaskRequest::after): sem status informado, vale o mapeamento salvo do par de quadros (BoardFieldMapping) ou o status
 * atual, que precisa existir no quadro de destino.
 */
class MoveTaskRequest extends TaskRequest
{
    /** Sem status informado, aplica o mapeamento salvo do status atual para o quadro de destino. */
    protected function prepareForValidation(): void
    {
        $task = $this->editedTask();
        $board = TaskBoard::tryFrom((string) $this->input('board'));
        if ($this->has('status') || $task === null || $board === null || $board === $task->board || blank($task->status)) {
            return;
        }
        $saved = BoardFieldMapping::forPair($task->board, $board)['status'] ?? [];
        if (array_key_exists($task->status, $saved)) {
            $this->merge(['status' => $saved[$task->status]]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'board' => ['required', Rule::enum(TaskBoard::class)],
            'status' => ['sometimes', 'nullable', 'string', 'max:80'],
        ];
    }
}
