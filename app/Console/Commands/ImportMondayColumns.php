<?php

namespace App\Console\Commands;

use App\Models\MondayConnection;
use App\Services\MondayImport\ImportOptions;
use App\Services\MondayImport\MondayTaskImporter;
use App\TaskBoard;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Throwable;

/**
 * Só a etapa `columns` da importação: cria as colunas dos quadros do Monday no Metrics (fixas ligadas, personalizadas
 * criadas), preenche os valores das personalizadas nas tasks já importadas (monday_item_id) e traz o histórico delas
 * do log de atividades. Idempotente; só lê o Monday.
 */
#[Signature('metrics:import-columns
    {--board=all : Quadro: funil, backlog, tarefas ou all}
    {--dry-run : Lê o Monday e mostra o resumo sem gravar nada}')]
#[Description('Traz todas as colunas dos quadros do Monday para o Metrics e preenche os valores das colunas personalizadas nas tasks já importadas, só lendo o Monday')]
class ImportMondayColumns extends ImportMondayTasks
{
    public function handle(MondayTaskImporter $importer): int
    {
        $connection = MondayConnection::current();
        if ($connection->board_id === '' || ! $connection->token) {
            $this->warn('Monday não configurado: nada a importar.');

            return self::FAILURE;
        }
        $board = mb_strtolower(trim((string) $this->option('board')));
        $boards = $board === 'all' ? TaskBoard::cases() : array_filter([TaskBoard::tryFrom($board)]);
        if ($boards === []) {
            $this->error('Quadro inválido. Use funil, backlog, tarefas ou all.');

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');
        if ($dryRun) {
            $this->warn('Simulação (--dry-run): nada será gravado.');
        }

        try {
            $report = $importer->run($connection, new ImportOptions(array_values($boards), ['columns'], dryRun: $dryRun), fn (string $message) => $this->line($message));
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Falha na importação das colunas: '.$exception->getMessage());

            return self::FAILURE;
        }
        $this->summary($report);

        return $report->hasErrors() ? self::FAILURE : self::SUCCESS;
    }
}
