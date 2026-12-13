<?php

namespace App\Http\Controllers;

use App\Http\Requests\SprintRequest;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\User;
use App\Support\SprintRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * GestÃ£o das sprints prÃ³prias do Metrics (sem o quadro de Sprints do Monday): cadastro com numeraÃ§Ã£o sequencial,
 * encerramento levando as tasks nÃ£o concluÃ­das para a prÃ³xima sprint e reabertura.
 */
class SprintController extends Controller
{
    public function index(): JsonResponse
    {
        $sprints = Sprint::query()->with('tasks:tasks.id,tasks.status,tasks.archived_at')->orderByDesc('number')->get();
        $current = Sprint::current();

        return response()->json([
            'sprints' => $sprints->map(fn (Sprint $sprint): array => $this->present($sprint, $current)),
            'currentId' => $current?->id,
            'suggestedNumber' => $this->suggestedNumber(),
        ]);
    }

    public function store(SprintRequest $request): JsonResponse
    {
        $number = $request->validated('number') ?? $this->suggestedNumber();
        $sprint = Sprint::create([
            'number' => $number,
            'name' => filled($request->validated('name')) ? $request->validated('name') : "Sprint {$number}",
            'starts_on' => $request->validated('starts_on'),
            'ends_on' => $request->validated('ends_on'),
        ]);

        return response()->json(['sprint' => $this->present($sprint->load('tasks:tasks.id,tasks.status,tasks.archived_at'), Sprint::current())], 201);
    }

    public function update(SprintRequest $request, Sprint $sprint): JsonResponse
    {
        $number = $request->validated('number') ?? $sprint->number;
        $sprint->update([
            'number' => $number,
            'name' => filled($request->validated('name')) ? $request->validated('name') : "Sprint {$number}",
            'starts_on' => $request->validated('starts_on'),
            'ends_on' => $request->validated('ends_on'),
        ]);

        return response()->json(['sprint' => $this->present($sprint->load('tasks:tasks.id,tasks.status,tasks.archived_at'), Sprint::current())]);
    }

    /**
     * Encerra a sprint. Com "carry_over", as tasks que ainda exigem trabalho (SprintRules::isOpen) passam a fazer parte
     * tambÃ©m da prÃ³xima sprint aberta, e cada uma ganha a linha "sprints" no histÃ³rico.
     */
    public function complete(Request $request, Sprint $sprint): JsonResponse
    {
        $carryOver = $request->validate(['carry_over' => ['sometimes', 'boolean']])['carry_over'] ?? false;
        if ($sprint->isCompleted()) {
            throw ValidationException::withMessages(['sprint' => "A {$sprint->name} jÃ¡ estÃ¡ encerrada."]);
        }
        $next = $carryOver ? $sprint->next() : null;
        if ($carryOver && ! $next) {
            throw ValidationException::withMessages(['carry_over' => 'Crie a prÃ³xima sprint antes de levar as tasks pendentes para ela.']);
        }
        /** @var User $actor */
        $actor = $request->user();

        $carried = DB::transaction(function () use ($sprint, $next, $actor): int {
            $pending = $next
                ? $sprint->tasks()->whereNull('archived_at')->with('sprints:id')->get()->filter(fn (Task $task): bool => SprintRules::isOpen($task->status))
                : collect();
            foreach ($pending as $task) {
                Gate::authorize('update', $task);
            }
            $sprint->update(['completed_at' => now()]);
            foreach ($pending as $task) {
                $task->syncSprints([...$task->sprints->modelKeys(), $next->id], $actor);
            }

            return $pending->count();
        });

        return response()->json(['sprint' => $this->present($sprint->load('tasks:tasks.id,tasks.status,tasks.archived_at'), Sprint::current()), 'carriedOver' => $carried, 'nextSprintId' => $next?->id]);
    }

    public function reopen(Sprint $sprint): JsonResponse
    {
        $sprint->update(['completed_at' => null]);

        return response()->json(['sprint' => $this->present($sprint->load('tasks:tasks.id,tasks.status,tasks.archived_at'), Sprint::current())]);
    }

    private function suggestedNumber(): int
    {
        return (int) Sprint::query()->max('number') + 1;
    }

    /**
     * @return array{id: int, number: int, name: string, startsOn: ?string, endsOn: ?string, completedAt: ?string, isCurrent: bool, tasks: int, openTasks: int}
     */
    private function present(Sprint $sprint, ?Sprint $current): array
    {
        $tasks = $sprint->tasks->whereNull('archived_at');

        return [
            'id' => $sprint->id,
            'number' => $sprint->number,
            'name' => $sprint->name,
            'startsOn' => $sprint->starts_on?->toDateString(),
            'endsOn' => $sprint->ends_on?->toDateString(),
            'completedAt' => $sprint->completed_at?->toIso8601String(),
            'isCurrent' => $current?->is($sprint) ?? false,
            'tasks' => $tasks->count(),
            'openTasks' => $tasks->filter(fn (Task $task): bool => SprintRules::isOpen($task->status))->count(),
        ];
    }
}
