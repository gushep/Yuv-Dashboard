<?php

namespace App\Services;

use App\Models\Epic;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskEvent;
use App\Screen;
use App\TaskBoard;
use Illuminate\Support\Carbon;

/**
 * Lê o histórico próprio das tasks (task_events) no formato dos avisos e do resumo diário, como o TaskChangeReader faz
 * com o log do Monday.
 *
 * Avisam só os eventos das origens do Metrics (metrics, form, automation); "import" e "monday" já aconteceram fora
 * daqui e nunca avisam. Ficam de fora também a criação (quem cria é o autor; os responsáveis definidos na criação
 * chegam pelo evento "assignees"), os comentários (o TaskCommentService já avisa), os anexos e o checklist.
 *
 * Regra contra aviso em dobro na transição: a task do quadro Tarefas que já tem card no Monday, com o espelho
 * Metrics → Monday ligado (METRICS_MIRROR_TO_MONDAY), tem cada mudança levada ao card e lida de volta pelo log de
 * atividades a cada 15 minutos (TaskNotifier, DailyDigestBuilder e BombeiroNotifier). Nesse caso o aviso fica só com
 * o caminho do Monday ({@see self::coveredByMonday()}). Sem o espelho, a mudança não chega ao Monday e o aviso sai
 * pelo histórico próprio; Funil e Backlog não são lidos pelo log do Monday e sempre avisam pelo histórico próprio.
 *
 * @phpstan-import-type TaskChange from \App\Notifications\TaskActivityNotification
 */
class OwnTaskChangeReader
{
    /** Origens do histórico que geram avisos. */
    public const SOURCES = ['metrics', 'form', 'automation'];

    /** Campos do histórico fora de Task::TRACKED que também avisam. */
    private const EXTRA_FIELDS = ['assignees' => 'Responsável', 'sprints' => 'Sprint', 'deleted' => 'Lixeira', 'restored' => 'Lixeira'];

    /**
     * Link da task no Metrics: a tela Tarefas abre o modal da task pelo id próprio. Nada no Metrics leva ao Monday.
     */
    public static function taskLink(int $taskId): string
    {
        return url('/'.Screen::RawData->slug()).'?task='.$taskId;
    }

    /**
     * A mudança já é avisada pelo caminho do Monday (card do quadro Tarefas espelhado): ver a regra no topo da classe.
     * Com as tasks próprias como fonte (METRICS_TASKS_SOURCE=metrics) o log do Monday não é mais lido, então o aviso
     * sempre sai pelo histórico próprio.
     */
    public static function coveredByMonday(Task $task): bool
    {
        return $task->board === TaskBoard::Tasks && filled($task->monday_item_id) && (bool) config('metrics.mirror_to_monday')
            && config('metrics.tasks_source') !== 'metrics';
    }

    /**
     * O evento vira aviso (origem do Metrics e campo acompanhado)?
     */
    public function notifiable(TaskEvent $event): bool
    {
        $field = (string) $event->field;

        return in_array((string) $event->source, self::SOURCES, true)
            && (array_key_exists($field, Task::TRACKED) || array_key_exists($field, self::EXTRA_FIELDS));
    }

    /**
     * Tipo do aviso: status, mudança de quadro, arquivamento, exclusão, restauração ou outro campo.
     */
    public function kind(TaskEvent $event): string
    {
        return match ((string) $event->field) {
            'status' => 'status',
            'board' => 'moved',
            'archived_at' => $event->to_value === null ? 'unarchived' : 'archived',
            'deleted' => 'deleted',
            'restored' => 'restored',
            default => 'change',
        };
    }

    /**
     * Preferência que liga o aviso (NotificationPreferences::EVENTS): status ou demais alterações.
     */
    public static function preference(string $kind): string
    {
        return $kind === 'status' ? 'status' : 'changes';
    }

    /**
     * Pessoas que passaram a ser responsáveis no evento.
     *
     * @return list<int>
     */
    public function assignedUserIds(TaskEvent $event): array
    {
        if ($event->field !== 'assignees') {
            return [];
        }

        return array_values(array_diff(array_map('intval', (array) $event->to_value), array_map('intval', (array) $event->from_value)));
    }

    /**
     * Ids das pessoas citadas nos eventos (quem mudou e responsáveis antes e depois), para buscar os nomes de uma vez.
     *
     * @param  iterable<TaskEvent>  $events
     * @return list<int>
     */
    public function peopleIds(iterable $events): array
    {
        $ids = [];
        foreach ($events as $event) {
            $ids[] = (int) $event->user_id;
            if ($event->field === 'assignees') {
                array_push($ids, ...array_map('intval', (array) $event->from_value), ...array_map('intval', (array) $event->to_value));
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * A mudança como os avisos mostram.
     *
     * @param  array<int, string>  $names  nomes das pessoas por id
     * @return TaskChange
     */
    public function change(TaskEvent $event, Task $task, array $names): array
    {
        $field = (string) $event->field;
        $kind = $this->kind($event);
        $plain = in_array($kind, ['archived', 'unarchived', 'deleted', 'restored'], true);

        return [
            'kind' => $kind,
            'item_id' => (string) $task->getKey(),
            'task_id' => (int) $task->getKey(),
            'item_name' => filled($task->name) ? (string) $task->name : 'Task '.$task->getKey(),
            'item_url' => self::taskLink((int) $task->getKey()),
            'field' => Task::TRACKED[$field] ?? self::EXTRA_FIELDS[$field] ?? $field,
            'from' => $plain ? '' : $this->text($field, $event->from_value, $names),
            'to' => $plain ? '' : $this->text($field, $event->to_value, $names),
            'text' => '',
            'actor' => $event->user_id === null ? '' : ($names[(int) $event->user_id] ?? ''),
            'occurred_at' => $event->occurred_at->toIso8601String(),
        ];
    }

    /**
     * Resumo de uma linha de cada task: quadro, tipo e prioridade.
     */
    public function details(Task $task): string
    {
        return implode(' · ', array_filter([
            $task->board->label(),
            $task->type,
            filled($task->priority) ? 'Prioridade '.$task->priority : null,
        ], fn (mixed $part): bool => filled($part)));
    }

    /**
     * Valor do histórico em texto: rótulo do quadro, sim/não, horas, data, nome do épico, da demanda, das sprints e
     * das pessoas.
     *
     * @param  array<int, string>  $names
     */
    public function text(string $field, mixed $value, array $names = []): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '';
        }

        return match ($field) {
            'board' => TaskBoard::tryFrom((string) $value)?->label() ?? (string) $value,
            'production_bug', 'rework', 'new_feature', 'planned' => is_bool($value) ? ($value ? 'Sim' : 'Não') : (string) $value,
            'estimate_hours', 'real_hours' => rtrim(rtrim(number_format((float) $value, 2, ',', ''), '0'), ',').'h',
            'starts_on', 'completed_on' => Carbon::parse((string) $value)->format('d/m/Y'),
            'epic_id' => (string) (Epic::query()->whereKey((int) $value)->value('name') ?? 'Épico '.$value),
            'demand_id' => (string) (Task::withTrashed()->whereKey((int) $value)->value('name') ?? 'Task '.$value),
            'sprints' => Sprint::query()->whereKey(array_map('intval', (array) $value))->orderBy('number')->pluck('name')->implode(', '),
            'assignees' => implode(', ', array_filter(array_map(fn (mixed $id): string => $names[(int) $id] ?? '', (array) $value))),
            default => is_scalar($value) ? trim((string) $value) : '',
        };
    }
}
