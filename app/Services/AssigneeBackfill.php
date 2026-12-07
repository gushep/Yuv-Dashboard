<?php

namespace App\Services;

use App\Models\Task;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Leva para os responsáveis locais (task_user) a pessoa que já era responsável no Monday quando a conta dela ganha o
 * vínculo (monday_user_id) depois da importação. A importação só casa as pessoas que já tinham conta vinculada; as
 * demais ficam apenas em tasks.monday_people, e a task aparece "Sem responsável" no Metrics.
 *
 * Regras:
 * - Só tasks vindas do Monday (monday_item_id) cujo monday_people tem o id do Monday da conta; o casamento é só pelo id.
 * - Só acrescenta: não tira ninguém, nem quando o vínculo muda de uma pessoa do Monday para outra.
 * - Tasks em que alguém já mexeu nos responsáveis pelo Metrics (evento "assignees" de origem metrics, form ou
 *   automation) ficam como estão: a decisão local vale mais que o Monday.
 * - Cada task alterada ganha uma linha no histórico com origem "import" e sem autor, como as linhas da importação. Essa
 *   origem não gera avisos (OwnTaskNotifier), não vai ao espelho (MondayMirror) e não conta como mudança local de
 *   responsáveis nas leituras do snapshot. Por segurança, roda também dentro de MondayMirror::withoutMirroring.
 */
class AssigneeBackfill
{
    /** Origem das linhas do histórico gravadas aqui. */
    public const SOURCE = 'import';

    /**
     * Acrescenta a conta às tasks do Monday em que ela era responsável.
     * Os candidatos são apenas uma pré-seleção ordenada. A escrita relê task, eventos e pivô sob bloqueio,
     * inclusive se a transação já tiver um snapshot de leitura anterior. syncAssignees usa o mesmo lock no pai.
     *
     * @return list<int> ids das tasks que ganharam (ou ganhariam, em simulação) a conta como responsável
     */
    public function forUser(User $user, bool $dryRun = false): array
    {
        $mondayId = trim((string) $user->monday_user_id);
        if ($mondayId === '') {
            return [];
        }
        $tasks = $this->candidates($user, $mondayId);
        if ($dryRun || $tasks === []) {
            return array_map(fn (Task $task): int => (int) $task->getKey(), $tasks);
        }

        return MondayMirror::withoutMirroring(fn (): array => DB::transaction(function () use ($tasks, $user, $mondayId): array {
            $changed = [];
            foreach ($tasks as $candidate) {
                $task = Task::withTrashed()->whereKey($candidate->getKey())->lockForUpdate()->first();
                if ($task === null || $task->monday_item_id === null || ! $this->hasMondayPerson($task, $mondayId)) {
                    continue;
                }

                if ($task->events()->where('field', 'assignees')->whereIn('source', MondayMirror::SOURCES)
                    ->reorder('id')->lockForUpdate()->first(['id']) !== null) {
                    continue;
                }

                $before = $task->assignees()->newPivotQuery()->orderBy('user_id')->lockForUpdate()
                    ->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
                if (in_array((int) $user->getKey(), $before, true)) {
                    continue;
                }

                $task->assignees()->attach($user->getKey());
                $after = collect([...$before, (int) $user->getKey()])->sort()->values()->all();
                $task->events()->create([
                    'user_id' => null, 'field' => 'assignees', 'from_value' => $before, 'to_value' => $after,
                    'source' => self::SOURCE, 'occurred_at' => now(),
                ]);
                $changed[] = (int) $task->getKey();
            }

            return $changed;
        }));
    }

    /**
     * Roda para todas as contas vinculadas ao Monday.
     *
     * @return list<array{user: User, tasks: list<int>}> só as contas com alguma task
     */
    public function all(bool $dryRun = false): array
    {
        $results = [];
        User::query()->whereNotNull('monday_user_id')->where('monday_user_id', '<>', '')->orderBy('id')
            ->each(function (User $user) use ($dryRun, &$results): void {
                $tasks = $this->forUser($user, $dryRun);
                if ($tasks !== []) {
                    $results[] = ['user' => $user, 'tasks' => $tasks];
                }
            });

        return $results;
    }

    /**
     * @return list<Task>
     */
    private function candidates(User $user, string $mondayId): array
    {
        $pattern = '%"'.addcslashes($mondayId, '%_\\').'"%';

        return Task::withTrashed()
            ->whereNotNull('monday_item_id')
            ->whereNotNull('monday_people')
            ->where('monday_people', 'like', $pattern)
            ->whereDoesntHave('assignees', fn (Builder $query) => $query->whereKey($user->getKey()))
            ->whereDoesntHave('events', fn (Builder $query) => $query->where('field', 'assignees')->whereIn('source', MondayMirror::SOURCES))
            ->orderBy('id')
            ->get(['id', 'monday_item_id', 'monday_people'])
            ->filter(fn (Task $task): bool => $this->hasMondayPerson($task, $mondayId))
            ->values()->all();
    }

    private function hasMondayPerson(Task $task, string $mondayId): bool
    {
        return collect($task->monday_people ?? [])
            ->contains(fn (mixed $person): bool => is_array($person) && (string) ($person['id'] ?? '') === $mondayId);
    }
}
