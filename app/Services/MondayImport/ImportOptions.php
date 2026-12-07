<?php

namespace App\Services\MondayImport;

use App\TaskBoard;
use Illuminate\Support\Carbon;

/**
 * O que a importação do Monday traz: quadros, etapas, a partir de quando e se grava ou só simula. Com `pull`, é a
 * sincronização incremental da convivência (metrics:pull-monday): só aplica o que mudou, com eventos de origem
 * "monday" e a regra de conflito (o Metrics vence quando alterou o campo depois do Monday).
 */
final readonly class ImportOptions
{
    /** Etapas; `columns` traz as colunas dos quadros, os valores das personalizadas e o histórico delas. */
    public const STEPS = ['sprints', 'epics', 'columns', 'items', 'archived', 'comments', 'attachments', 'history'];

    /**
     * @param  list<TaskBoard>  $boards
     * @param  list<string>  $steps
     */
    public function __construct(
        public array $boards = [TaskBoard::Funnel, TaskBoard::Backlog, TaskBoard::Tasks],
        public array $steps = self::STEPS,
        public ?Carbon $since = null,
        public bool $dryRun = false,
        public bool $pull = false,
    ) {}

    public function runs(string $step): bool
    {
        return in_array($step, $this->steps, true);
    }
}
