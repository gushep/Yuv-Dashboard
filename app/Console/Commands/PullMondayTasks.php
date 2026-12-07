<?php

namespace App\Console\Commands;

use App\Models\MondayConnection;
use App\Services\MondayImport\ImportOptions;
use App\Services\MondayImport\MondayTaskImporter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Sincronização Monday → Metrics durante a convivência: traz o que mudou no Monday desde a última rodada (cards,
 * vínculos, arquivados, comentários, anexos e o histórico do log) para as tasks próprias, com eventos de origem
 * "monday" e sem espelhar de volta. Só roda com METRICS_PULL_FROM_MONDAY ligado.
 */
#[Signature('metrics:pull-monday
    {--since= : A partir de quando (AAAA-MM-DD ou AAAA-MM-DD HH:MM); padrão: a última sincronização bem-sucedida}')]
#[Description('Traz para as tasks do Metrics o que mudou no Monday desde a última rodada (convivência), sem espelhar de volta; só com METRICS_PULL_FROM_MONDAY ligado')]
class PullMondayTasks extends ImportMondayTasks
{
    /** Início da última rodada sem erros. */
    public const LAST_PULL_KEY = 'metrics:pull-monday:last';

    /** Margem sobre a última rodada, para eventos que o Monday registra com atraso. */
    private const OVERLAP_MINUTES = 10;

    /** Primeira rodada sem data informada: o último dia. */
    private const FIRST_PULL_HOURS = 24;

    public function handle(MondayTaskImporter $importer): int
    {
        if (! config('metrics.pull_from_monday')) {
            $this->warn('Sincronização do Monday desligada (METRICS_PULL_FROM_MONDAY): nada a trazer.');

            return self::SUCCESS;
        }
        $connection = MondayConnection::current();
        if ($connection->board_id === '' || ! $connection->token) {
            $this->warn('Monday não configurado: nada a trazer.');

            return self::SUCCESS;
        }
        $since = $this->since();
        if ($since === null) {
            return self::FAILURE;
        }
        $startedAt = now();
        $this->line('Trazendo do Monday o que mudou desde '.$since->format('d/m/Y H:i').'...');

        try {
            $report = $importer->run($connection, new ImportOptions(since: $since, pull: true), fn (string $message) => $this->line($message));
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Falha na sincronização: '.$exception->getMessage());

            return self::FAILURE;
        }
        $this->summary($report);
        if ($report->hasErrors()) {
            return self::FAILURE;
        }
        Cache::forever(self::LAST_PULL_KEY, $startedAt->toIso8601String());

        return self::SUCCESS;
    }

    private function since(): ?Carbon
    {
        $option = trim((string) $this->option('since'));
        if ($option !== '') {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2})?$/', $option)) {
                $this->error('Data inválida em --since. Use AAAA-MM-DD ou AAAA-MM-DD HH:MM.');

                return null;
            }

            return Carbon::parse($option);
        }
        $last = Cache::get(self::LAST_PULL_KEY);

        return is_string($last) ? Carbon::parse($last)->setTimezone(config('app.timezone'))->subMinutes(self::OVERLAP_MINUTES) : now()->subHours(self::FIRST_PULL_HOURS);
    }
}
