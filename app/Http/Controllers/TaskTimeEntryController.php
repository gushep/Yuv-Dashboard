<?php

namespace App\Http\Controllers;

use App\Models\Task;
use App\Models\TaskTimeEntry;
use App\Services\TaskService;
use App\Services\TaskTimeTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Rastreamento de tempo da task: iniciar e parar o cronômetro, lançar tempo à mão e excluir os próprios lançamentos.
 * Toda ação devolve os lançamentos, o total e a task atualizada (o tempo real muda ao parar, lançar ou excluir). As
 * regras ficam no TaskTimeTracker.
 */
class TaskTimeEntryController extends Controller
{
    public function __construct(private TaskTimeTracker $tracker, private TaskService $tasks) {}

    public function index(Request $request, Task $task): JsonResponse
    {
        return response()->json($this->tracker->summary($task, $request->user()));
    }

    public function start(Request $request, Task $task): JsonResponse
    {
        $stopped = $this->tracker->start($task, $request->user())['stopped'];

        return $this->respond($request, $task, 200, $stopped);
    }

    public function stop(Request $request, Task $task): JsonResponse
    {
        $this->tracker->stop($task, $request->user());

        return $this->respond($request, $task);
    }

    /** Lançamento manual: duração em minutos e o dia em que o trabalho foi feito (hoje ou antes). */
    public function store(Request $request, Task $task): JsonResponse
    {
        $data = $request->validate([
            'minutes' => ['required', 'integer', 'min:1', 'max:'.TaskTimeTracker::MAX_MANUAL_MINUTES],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'minutes.required' => 'Informe a duração.',
            'minutes.integer' => 'A duração deve ser um número inteiro de minutos.',
            'minutes.min' => 'A duração deve ser de pelo menos 1 minuto.',
            'minutes.max' => 'A duração deve ser de no máximo 24 horas por lançamento.',
            'date.required' => 'Informe a data.',
            'date.date_format' => 'A data deve estar no formato AAAA-MM-DD.',
            'date.before_or_equal' => 'A data não pode ser no futuro.',
            'note.max' => 'A observação deve ter no máximo 255 caracteres.',
        ]);
        $this->tracker->addManual($task, $request->user(), (int) $data['minutes'], Carbon::createFromFormat('Y-m-d', $data['date']), $data['note'] ?? null);

        return $this->respond($request, $task, 201);
    }

    /** Cada pessoa exclui só os próprios lançamentos. */
    public function destroy(Request $request, Task $task, TaskTimeEntry $timeEntry): JsonResponse
    {
        abort_unless($timeEntry->user_id === $request->user()->id, 403, 'Você só pode excluir os seus lançamentos de tempo.');
        $this->tracker->remove($timeEntry);

        return $this->respond($request, $task);
    }

    /**
     * @param  list<Task>  $stopped  tasks em que o cronômetro anterior da pessoa parou (ao iniciar em outra)
     */
    private function respond(Request $request, Task $task, int $status = 200, array $stopped = []): JsonResponse
    {
        return response()->json([
            ...$this->tracker->summary($task, $request->user()),
            'task' => $this->tasks->detail($task->refresh()),
            'stoppedTasks' => array_map(fn (Task $other): array => $this->tasks->present($other->load(['assignees:id,name', 'sprints:id,number,name', 'epic:id,name'])), $stopped),
        ], $status);
    }
}
