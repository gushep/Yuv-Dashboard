<?php

namespace App\Observers;

use App\Models\Task;
use App\Services\BoardAutomationEngine;
use WeakMap;

/**
 * Histórico próprio das tasks: a criação, cada campo acompanhado que muda (com o valor anterior e o novo), o
 * arquivamento, a exclusão e a restauração. Quem mudou é a pessoa logada (vazio em comandos e importações).
 * Antes de gravar roda as automações do quadro (BoardAutomationEngine); os campos que elas preencheram entram no
 * histórico com a origem "automation", um evento por campo. Depois de gravar o histórico, o motor segue com as ações
 * que ficaram para depois do salvamento.
 */
class TaskObserver
{
    /** Textos longos: o histórico registra que mudaram, sem guardar o texto inteiro duas vezes. */
    public const LONG_TEXT = ['description', 'requirements'];

    /** Origem dos eventos gravados pelas automações. */
    public const AUTOMATION_SOURCE = 'automation';

    /**
     * Campos preenchidos pelas automações no salvamento em curso, por task. O observer é instanciado a cada evento,
     * por isso o estado fica num mapa estático que some junto com a task.
     *
     * @var WeakMap<Task, list<string>>|null
     */
    private static ?WeakMap $automated = null;

    public function __construct(private BoardAutomationEngine $automations) {}

    public function creating(Task $task): void
    {
        $this->runAutomations($task);
    }

    public function updating(Task $task): void
    {
        $this->runAutomations($task);
    }

    public function created(Task $task): void
    {
        $task->recordEvent('created', null, $task->board->value);
        foreach ($this->takeAutomated($task) as $field) {
            $task->recordEvent($field, null, $this->plain($field, $task->getAttributes()[$field] ?? null), source: self::AUTOMATION_SOURCE);
        }
        $this->automations->afterSave($task);
    }

    public function updated(Task $task): void
    {
        $automated = $this->takeAutomated($task);
        $previous = $task->getPrevious();
        foreach (array_keys(Task::TRACKED) as $field) {
            if (! $task->wasChanged($field)) {
                continue;
            }
            if (in_array($field, self::LONG_TEXT, true)) {
                $task->recordEvent($field, null, null);

                continue;
            }
            $from = $this->plain($field, $previous[$field] ?? null);
            $to = $this->plain($field, $task->getAttributes()[$field] ?? null);
            if ($from !== $to) {
                $task->recordEvent($field, $from, $to, source: in_array($field, $automated, true) ? self::AUTOMATION_SOURCE : 'metrics');
            }
        }
        $this->automations->afterSave($task);
    }

    public function deleted(Task $task): void
    {
        if (! $task->isForceDeleting()) {
            $task->recordEvent('deleted', null, null);
        }
    }

    public function restored(Task $task): void
    {
        $task->recordEvent('restored', null, null);
    }

    private function runAutomations(Task $task): void
    {
        self::$automated ??= new WeakMap;
        self::$automated[$task] = $this->automations->beforeSave($task);
    }

    /**
     * @return list<string>
     */
    private function takeAutomated(Task $task): array
    {
        if (self::$automated === null) {
            return [];
        }
        $fields = self::$automated[$task] ?? [];
        unset(self::$automated[$task]);

        return $fields;
    }

    /**
     * Valor bruto do banco no formato do histórico: sim/não, número como número, data como AAAA-MM-DD, o resto como
     * texto. Público para a importação e a sincronização do Monday gravarem no mesmo formato.
     */
    public static function plain(string $field, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match (true) {
            in_array($field, ['production_bug', 'rework', 'new_feature'], true) => (bool) $value,
            in_array($field, ['estimate_hours', 'real_hours', 'remaining_hours'], true) => (float) $value,
            in_array($field, ['epic_id', 'demand_id'], true) => (int) $value,
            in_array($field, ['starts_on', 'completed_on'], true) => substr((string) $value, 0, 10),
            default => (string) $value,
        };
    }
}
