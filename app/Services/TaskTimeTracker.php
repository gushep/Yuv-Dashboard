<?php

namespace App\Services;

use App\Models\Task;
use App\Models\TaskTimeEntry;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rastreamento de tempo das tasks (coluna "Rastreamento de tempo", como no Monday). Cada pessoa tem no máximo um
 * cronômetro rodando: iniciar outro para o anterior. Parar o cronômetro ou lançar tempo à mão soma as horas no tempo
 * real da task, e excluir um lançamento encerrado tira as mesmas horas; o TaskObserver grava a mudança do tempo real no
 * histórico, assinada por quem fez. A permissão (editar a task) é conferida por quem chama.
 */
class TaskTimeTracker
{
    /** Maior duração de um lançamento manual, em minutos (um dia). */
    public const MAX_MANUAL_MINUTES = 1440;

    /**
     * Inicia o cronômetro da pessoa na task, parando o que estiver rodando em outra task. Se já roda nesta, segue.
     *
     * @return array{entry: TaskTimeEntry, stopped: list<Task>} o cronômetro e as tasks em que outro cronômetro parou
     */
    public function start(Task $task, User $user): array
    {
        return DB::transaction(function () use ($task, $user): array {
            $running = TaskTimeEntry::query()->running()->where('user_id', $user->id)->lockForUpdate()->get();
            $current = $running->firstWhere('task_id', $task->id);
            $stopped = [];
            foreach ($running as $entry) {
                if ($entry->isNot($current)) {
                    $this->finish($entry);
                    $stopped[] = $entry->task_id;
                }
            }

            return [
                'entry' => $current ?? $task->timeEntries()->create(['user_id' => $user->id, 'started_at' => now(), 'seconds' => 0]),
                'stopped' => Task::query()->whereKey($stopped)->get()->all(),
            ];
        });
    }

    /**
     * Para o cronômetro da pessoa na task e soma o tempo no tempo real.
     *
     * @throws ValidationException
     */
    public function stop(Task $task, User $user): TaskTimeEntry
    {
        return DB::transaction(function () use ($task, $user): TaskTimeEntry {
            $entry = $task->timeEntries()->running()->where('user_id', $user->id)->lockForUpdate()->first();
            if ($entry === null) {
                throw ValidationException::withMessages(['timer' => 'Você não tem cronômetro rodando nesta task.']);
            }

            return $this->finish($entry);
        });
    }

    /**
     * Lançamento manual: a duração no dia informado, somada ao tempo real. Começa ao meio-dia, para o dia mostrado ser
     * o mesmo em qualquer fuso do time.
     */
    public function addManual(Task $task, User $user, int $minutes, Carbon $date, ?string $note = null): TaskTimeEntry
    {
        return DB::transaction(function () use ($task, $user, $minutes, $date, $note): TaskTimeEntry {
            $startedAt = $date->copy()->setTime(12, 0);
            $entry = $task->timeEntries()->create([
                'user_id' => $user->id,
                'started_at' => $startedAt,
                'stopped_at' => $startedAt->copy()->addMinutes($minutes),
                'seconds' => $minutes * 60,
                'note' => filled($note) ? $note : null,
            ]);
            $this->addHours($task, $entry->hours());

            return $entry;
        });
    }

    /**
     * Exclui o lançamento; se já estava encerrado, tira as horas dele do tempo real.
     */
    public function remove(TaskTimeEntry $entry): void
    {
        DB::transaction(function () use ($entry): void {
            $task = $entry->task;
            $hours = $entry->isRunning() ? 0.0 : $entry->hours();
            $entry->delete();
            if ($task !== null && $hours > 0) {
                $this->addHours($task, -$hours);
            }
        });
    }

    /**
     * Lançamentos da task (mais recentes primeiro), o total encerrado e o cronômetro da pessoa, se estiver rodando.
     *
     * @return array{entries: list<array<string, mixed>>, totalSeconds: int, runningSince: string|null}
     */
    public function summary(Task $task, User $viewer): array
    {
        $entries = $task->timeEntries()->with('user:id,name')->latest('started_at')->latest('id')->get();
        $mine = $entries->first(fn (TaskTimeEntry $entry): bool => $entry->isRunning() && $entry->user_id === $viewer->id);

        return [
            'entries' => $entries->map(fn (TaskTimeEntry $entry): array => $entry->toPayload($viewer))->values()->all(),
            'totalSeconds' => (int) $entries->sum('seconds'),
            'runningSince' => $mine?->started_at->toIso8601String(),
        ];
    }

    private function finish(TaskTimeEntry $entry): TaskTimeEntry
    {
        $entry->update(['stopped_at' => now(), 'seconds' => max(0, (int) $entry->started_at->diffInSeconds(now()))]);
        $task = Task::query()->find($entry->task_id);
        if ($task !== null) {
            $this->addHours($task, $entry->hours());
        }

        return $entry;
    }

    /**
     * Soma (ou tira) horas do tempo real, sem deixar negativo. O TaskObserver registra a mudança no histórico.
     */
    private function addHours(Task $task, float $hours): void
    {
        if ($hours === 0.0) {
            return;
        }
        $task->update(['real_hours' => max(0, round((float) $task->real_hours + $hours, 2))]);
    }
}
