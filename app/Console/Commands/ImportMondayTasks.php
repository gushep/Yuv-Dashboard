<?php

namespace App\Console\Commands;

use App\Models\MondayConnection;
use App\Services\MondayImport\ImportOptions;
use App\Services\MondayImport\ImportReport;
use App\Services\MondayImport\MondayTaskImporter;
use App\TaskBoard;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

#[Signature('metrics:import-monday
    {--board=all : Quadro a importar: funil, backlog, tarefas ou all}
    {--only= : Etapas separadas por vírgula: sprints, epics, columns, items, archived, comments, attachments, history (padrão: todas)}
    {--since= : Só o que mudou a partir desta data (AAAA-MM-DD)}
    {--dry-run : Lê o Monday e mostra o resumo sem gravar nada}')]
#[Description('Importa as tasks do Monday (Funil, Backlog e Tarefas, com sprints, épicos, colunas, comentários, anexos e histórico) para as tabelas próprias do Metrics, só lendo o Monday')]
class ImportMondayTasks extends Command
{
    private const LABELS = [
        'sprints' => 'Sprints', 'epics' => 'Épicos', 'tasks' => 'Tasks', 'links' => 'Vínculos', 'archived' => 'Arquivados', 'comments' => 'Comentários',
        'attachments' => 'Anexos', 'history' => 'Histórico', 'conflicts' => 'Conflitos (Metrics venceu)', 'quadros' => 'Quadros',
        'columns' => 'Colunas', 'values' => 'Valores das colunas personalizadas',
    ];

    public function handle(MondayTaskImporter $importer): int
    {
        $connection = MondayConnection::current();
        if ($connection->board_id === '' || ! $connection->token) {
            $this->warn('Monday não configurado: nada a importar.');

            return self::FAILURE;
        }
        $options = $this->importOptions();
        if ($options === null) {
            return self::FAILURE;
        }
        if ($options->dryRun) {
            $this->warn('Simulação (--dry-run): nada será gravado.');
        }

        try {
            $report = $importer->run($connection, $options, fn (string $message) => $this->line($message));
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Falha na importação: '.$exception->getMessage());

            return self::FAILURE;
        }
        $this->summary($report);

        return $report->hasErrors() ? self::FAILURE : self::SUCCESS;
    }

    private function importOptions(): ?ImportOptions
    {
        $board = mb_strtolower(trim((string) $this->option('board')));
        $boards = $board === 'all' ? TaskBoard::cases() : array_filter([TaskBoard::tryFrom($board)]);
        if ($boards === []) {
            $this->error('Quadro inválido. Use funil, backlog, tarefas ou all.');

            return null;
        }
        $steps = filled($this->option('only')) ? array_values(array_unique(array_map('trim', explode(',', mb_strtolower((string) $this->option('only')))))) : ImportOptions::STEPS;
        $invalid = array_diff($steps, ImportOptions::STEPS);
        if ($invalid !== []) {
            $this->error('Etapa inválida: '.implode(', ', $invalid).'. Use '.implode(', ', ImportOptions::STEPS).'.');

            return null;
        }
        $since = null;
        if (filled($this->option('since'))) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $this->option('since'))) {
                $this->error('Data inválida em --since. Use AAAA-MM-DD.');

                return null;
            }
            $since = Carbon::parse((string) $this->option('since'))->startOfDay();
        }

        return new ImportOptions(array_values($boards), $steps, $since, (bool) $this->option('dry-run'));
    }

    protected function summary(ImportReport $report): void
    {
        foreach ($report->messages as $message) {
            $this->warn($message);
        }
        $rows = [];
        foreach ($report->counts() as $entity => $counts) {
            $rows[] = [self::LABELS[$entity] ?? $entity, $counts['created'], $counts['updated'], $counts['skipped'], $counts['errors']];
        }
        $this->table(['', 'Criados', 'Atualizados', 'Pulados', 'Erros'], $rows);
    }
}
