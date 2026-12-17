<?php

namespace App\Console\Commands;

use App\Models\Epic;
use App\Models\MondayConnection;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TaskFieldOption;
use App\Models\TaskMirrorChange;
use App\Models\User;
use App\Services\AssigneeBackfill;
use App\Services\MondayImport\MondayImportClient;
use App\Services\MondayImport\MondayItemMapper;
use App\Services\StatusSimplification;
use App\Support\TaskStatuses;
use App\TaskBoard;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Prontidão para o corte do épico "Metrics como ferramenta única": confere banco, opções dos campos, contagens contra o
 * Monday (só leitura), sprint atual, contas ligadas ao Monday, espelho e as chaves de configuração. Não grava nada.
 */
#[Signature('metrics:cutover-check
    {--tolerance=2 : Diferença aceita entre as contagens do Metrics e do Monday, em % do Monday}
    {--skip-comments : Não conta os comentários no Monday (leitura mais demorada)}')]
#[Description('Confere se o Metrics está pronto para virar a fonte das tasks (só leitura, inclusive no Monday) e sai com código 1 se algum item falhar')]
class CutoverCheck extends Command
{
    private const OK = 'OK';

    private const FAIL = 'FALHA';

    private const WARN = 'AVISO';

    /** Quantos nomes aparecem nas listas do resumo. */
    private const NAMES_SHOWN = 10;

    private int $failures = 0;

    private int $warnings = 0;

    private float $tolerance = 0;

    public function handle(Migrator $migrator, MondayImportClient $client, AssigneeBackfill $backfill): int
    {
        $tolerance = (string) $this->option('tolerance');
        if (! is_numeric($tolerance) || (float) $tolerance < 0) {
            $this->error('Tolerância inválida: use um número a partir de 0 (porcentagem).');

            return self::FAILURE;
        }
        $this->tolerance = (float) $tolerance;
        $this->failures = $this->warnings = 0;
        $this->line('Prontidão para o corte: Metrics como ferramenta única');

        $this->checkKeys();
        $this->checkMigrations($migrator);
        $this->checkFieldOptions();
        $this->checkStatuses();
        $this->checkCurrentSprint();
        $this->checkPeople($backfill);
        $this->checkBackgroundWork();
        $this->checkMondayCounts($client);

        $this->newLine();
        $this->line("Resultado: {$this->failures} falha(s) e {$this->warnings} aviso(s).");

        return $this->failures > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function checkKeys(): void
    {
        $source = (string) config('metrics.tasks_source');
        $values = sprintf('METRICS_TASKS_SOURCE=%s, METRICS_MIRROR_TO_MONDAY=%s, METRICS_PULL_FROM_MONDAY=%s',
            $source, $this->flag('metrics.mirror_to_monday'), $this->flag('metrics.pull_from_monday'));
        if (! in_array($source, ['monday', 'metrics'], true)) {
            $this->report(self::FAIL, 'Chaves', "{$values} (a fonte precisa ser monday ou metrics)");

            return;
        }
        $this->report(self::OK, 'Chaves', $values);
        if ($source === 'metrics' && ! config('metrics.mirror_to_monday')) {
            $this->report(self::WARN, 'Chaves', 'Fonte metrics com o espelho desligado: as outras áreas não verão no Monday o que mudar no Metrics.');
        }
    }

    private function checkMigrations(Migrator $migrator): void
    {
        if (! $migrator->repositoryExists()) {
            $this->report(self::FAIL, 'Migrations', 'Tabela de migrations não encontrada: rode php artisan migrate --force.');

            return;
        }
        $files = array_keys($migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()]));
        $pending = array_values(array_diff($files, $migrator->getRepository()->getRan()));
        if ($pending === []) {
            $this->report(self::OK, 'Migrations', count($files).' aplicada(s), nenhuma pendente.');

            return;
        }
        $this->report(self::FAIL, 'Migrations', count($pending).' pendente(s): '.$this->names($pending).'. Rode php artisan migrate --force.');
    }

    private function checkFieldOptions(): void
    {
        $counts = TaskFieldOption::query()->global()->whereNull('archived_at')
            ->selectRaw('field, count(*) as total')->groupBy('field')->pluck('total', 'field');
        $summary = collect(['status' => 'status', 'type' => 'tipo', 'priority' => 'prioridade'])
            ->map(fn (string $label, string $field): string => "{$label} ".(int) ($counts[$field] ?? 0))->implode(', ');
        if ((int) ($counts['status'] ?? 0) === 0) {
            $this->report(self::FAIL, 'Opções dos campos', "{$summary}. Sem status cadastrados: rode php artisan monday:sync-field-options ou cadastre em Configurações.");

            return;
        }
        $this->report(self::OK, 'Opções dos campos', $summary.' (valem para todos os quadros).');
    }

    /**
     * 12 status oficiais: nenhuma task (inclusive arquivada ou na lixeira) com status fora deles, nenhuma task numa sprint
     * fora dos 6 da sprint e, depois da migração 2026_12_17_100000, um evento "migration" de status por linha do backup.
     */
    private function checkStatuses(): void
    {
        $outside = DB::table('tasks')->whereNotNull('status')->where('status', '!=', '')->whereNotIn('status', TaskStatuses::OFFICIAL)
            ->selectRaw('status, count(*) as total')->groupBy('status')->orderByDesc('total')->pluck('total', 'status');
        if ($outside->isEmpty()) {
            $this->report(self::OK, 'Status das tasks', 'Todas nos 12 status oficiais.');
        } else {
            $this->report(self::FAIL, 'Status das tasks', $outside->sum().' task(s) fora dos 12 status oficiais: '
                .$this->names($outside->map(fn ($total, $status): string => "{$status} ({$total})")->values()->all()).'. Rode php artisan migrate --force.');
        }

        $inSprint = DB::table('tasks')->whereExists(fn ($query) => $query->select(DB::raw(1))->from('sprint_task')->whereColumn('sprint_task.task_id', 'tasks.id'))
            ->where(fn ($query) => $query->whereNull('status')->orWhereNotIn('status', TaskStatuses::SPRINT))->count();
        $this->report($inSprint === 0 ? self::OK : self::FAIL, 'Status nas sprints', $inSprint === 0
            ? 'Toda task ligada a uma sprint está num dos 6 status da sprint.'
            : "{$inSprint} task(s) ligada(s) a uma sprint fora dos 6 status da sprint (".implode(', ', TaskStatuses::SPRINT).').');

        if (! Schema::hasTable(StatusSimplification::TASK_BACKUP)) {
            $this->report(self::WARN, 'Migração dos status', 'Ainda não rodou (sem a tabela '.StatusSimplification::TASK_BACKUP.').');

            return;
        }
        $backup = DB::table(StatusSimplification::TASK_BACKUP)->whereNull('restored_at')->count();
        $eventIds = DB::table(StatusSimplification::TASK_BACKUP)->whereNull('restored_at')->pluck('migration_event_ids')
            ->flatMap(fn ($ids): array => json_decode((string) $ids, true) ?? [])->all();
        $events = 0;
        foreach (array_chunk($eventIds, 500) as $ids) {
            $events += DB::table('task_events')->whereIn('id', $ids)->where('source', StatusSimplification::SOURCE)->where('field', 'status')->count();
        }
        $this->report($backup === $events ? self::OK : self::FAIL, 'Migração dos status', "{$events} evento(s) de histórico \"".StatusSimplification::SOURCE."\" e {$backup} linha(s) no backup"
            .($backup === $events ? '.' : ' (deveriam ser iguais).'));
    }

    private function checkCurrentSprint(): void
    {
        $sprint = Sprint::current();
        if ($sprint === null) {
            $this->report(self::FAIL, 'Sprint atual', 'Nenhuma sprint aberta contém hoje: o Novo Ticket ficaria sem sprint. Importe as sprints ou crie a atual.');

            return;
        }
        $this->report(self::OK, 'Sprint atual', "{$sprint->name} ({$sprint->starts_on?->format('d/m')} a {$sprint->ends_on?->format('d/m')}).");
    }

    private function checkPeople(AssigneeBackfill $backfill): void
    {
        $users = User::query()->orderBy('name')->get(['id', 'name', 'monday_user_id']);
        $unlinked = $users->filter(fn (User $user): bool => blank($user->monday_user_id));
        $linked = $users->count() - $unlinked->count();
        if ($unlinked->isEmpty()) {
            $this->report(self::OK, 'Usuários', "{$linked} de {$users->count()} ligado(s) ao Monday.");
        } else {
            $this->report(self::WARN, 'Usuários', "{$linked} de {$users->count()} ligado(s) ao Monday. Sem ligação (não viram responsáveis no espelho): "
                .$this->names($unlinked->pluck('name')->all()).'.');
        }

        $pending = $backfill->all(dryRun: true);
        if ($pending === []) {
            $this->report(self::OK, 'Atribuições locais', 'Nenhum vínculo pendente para contas ligadas ao Monday.');
        } else {
            $total = array_sum(array_map(fn (array $result): int => count($result['tasks']), $pending));
            $names = array_map(fn (array $result): string => $result['user']->name.' ('.count($result['tasks']).' task(s))', $pending);
            $this->report(self::FAIL, 'Atribuições locais', "{$total} vínculo(s) pendente(s) em task_user para ".count($pending).' conta(s): '
                .$this->names($names).'. Rode php artisan metrics:link-assignees.');
        }

        $known = $users->pluck('monday_user_id')->filter()->map(fn ($id): string => (string) $id)->flip();
        $orphans = [];
        Task::withTrashed()->whereNotNull('monday_people')->select(['id', 'monday_people'])->lazyById()
            ->each(function (Task $task) use ($known, &$orphans): void {
                foreach ($task->monday_people ?? [] as $person) {
                    $id = (string) ($person['id'] ?? '');
                    if ($id !== '' && ! $known->has($id)) {
                        $orphans[$id] = (string) ($person['name'] ?? '') ?: "ID {$id}";
                    }
                }
            });
        if ($orphans === []) {
            $this->report(self::OK, 'Responsáveis históricos', 'Todos têm conta no Metrics.');

            return;
        }
        asort($orphans);
        $this->report(self::WARN, 'Responsáveis históricos', count($orphans).' sem conta no Metrics (aparecem só pelo nome): '.$this->names(array_values($orphans)).'.');
    }

    private function checkBackgroundWork(): void
    {
        if (config('metrics.mirror_to_monday')) {
            $queue = (string) config('queue.default');
            $this->report(self::WARN, 'Espelho', $queue === 'sync'
                ? 'Ligado com a fila sync: cada envio ao Monday roda na própria requisição.'
                : "Ligado com a fila {$queue}: precisa de um worker (php artisan queue:work) ou do agendador (schedule:work), que roda o metrics:mirror-retry a cada 15 min.");
            $pending = TaskMirrorChange::query()->count();
            $failed = TaskMirrorChange::query()->whereNotNull('failed_at')->count();
            $this->report($failed > 0 ? self::WARN : self::OK, 'Pendências do espelho', "{$pending} na fila e {$failed} com falha"
                .($failed > 0 ? ' (veja last_error em task_mirror_changes e rode php artisan metrics:mirror-retry --failed).' : '.'));
        } else {
            $this->report(self::OK, 'Espelho', 'Desligado: nada precisa de worker.');
        }
        if (config('metrics.pull_from_monday')) {
            $last = Cache::get(PullMondayTasks::LAST_PULL_KEY);
            $this->report(self::WARN, 'Sincronização do Monday', 'Ligada: depende do agendador (schedule:work) para o metrics:pull-monday a cada 15 min. Última rodada sem erros: '
                .(is_string($last) ? Carbon::parse($last)->setTimezone(config('app.timezone'))->format('d/m/Y H:i') : 'nunca').'.');
        }
    }

    private function checkMondayCounts(MondayImportClient $client): void
    {
        $connection = MondayConnection::query()->find(1);
        if ($connection === null) {
            $this->report(self::FAIL, 'Contagens no Monday', 'Conexão do Monday não cadastrada: contagens não conferidas.');

            return;
        }
        $token = (string) $connection->token;
        $boards = [
            TaskBoard::Funnel->value => (string) $connection->roadmap_board_id,
            TaskBoard::Backlog->value => (string) $connection->backlog_board_id,
            TaskBoard::Tasks->value => (string) $connection->board_id,
        ];
        $missing = array_keys(array_filter($boards, fn (string $id): bool => $id === ''));
        if ($token === '' || $missing !== []) {
            $this->report(self::FAIL, 'Contagens no Monday', 'Monday não configurado ('.($token === '' ? 'falta o token' : 'falta o quadro '.implode(', ', $missing)).'): contagens não conferidas.');

            return;
        }

        $activeItems = [];
        foreach ($boards as $board => $boardId) {
            $label = 'Tasks do '.TaskBoard::from($board)->label();
            try {
                $ids = $this->itemIds($client, $token, $boardId);
            } catch (Throwable $exception) {
                $this->report(self::FAIL, $label, 'Falha ao ler o Monday: '.$exception->getMessage());

                continue;
            }
            $activeItems = [...$activeItems, ...$ids];
            $this->compare($label, $this->importedTasks()->where('board', $board)->count(), count($ids));
        }

        try {
            $columns = $client->columns($token, $boards[TaskBoard::Tasks->value]);
            $this->compareLinkedBoard($client, $connection, $token, $columns, 'Sprint', 'sprint', 'Sprints', Sprint::query()->whereNotNull('monday_item_id')->count(),
                fn (array $item): bool => (bool) preg_match('/\bSprint\s*\d+\b/iu', (string) ($item['name'] ?? '')));
            $this->compareLinkedBoard($client, $connection, $token, $columns, 'Epico', 'epico', 'Épicos', Epic::query()->whereNotNull('monday_item_id')->count());
        } catch (Throwable $exception) {
            $this->report(self::FAIL, 'Sprints e épicos', 'Falha ao ler o Monday: '.$exception->getMessage());
        }

        $this->compareComments($client, $token, $activeItems);
    }

    /**
     * Comentários (com as respostas) dos cards ativos no Monday contra os importados das tasks ativas.
     *
     * @param  list<string>  $itemIds
     */
    private function compareComments(MondayImportClient $client, string $token, array $itemIds): void
    {
        if ($this->option('skip-comments')) {
            $this->report(self::WARN, 'Comentários', 'Não conferidos (--skip-comments).');

            return;
        }
        $monday = 0;
        try {
            foreach ($client->updates($token, $itemIds) as $updates) {
                foreach ($updates as $update) {
                    $monday += 1 + count($update['replies'] ?? []);
                }
            }
        } catch (Throwable $exception) {
            $this->report(self::FAIL, 'Comentários', 'Falha ao ler o Monday: '.$exception->getMessage());

            return;
        }
        $metrics = TaskComment::query()->whereNotNull('monday_update_id')
            ->whereHas('task', fn (Builder $query) => $query->whereNotNull('monday_item_id')->whereNull('archived_at'))->count();
        $this->compare('Comentários', $metrics, $monday);
    }

    /**
     * Compara os itens do quadro ligado por uma coluna de relação do quadro de Tarefas (Sprint, Épico) com o banco.
     *
     * @param  list<array<string, mixed>>  $columns
     * @param  (callable(array<string, mixed>): bool)|null  $counts  quais itens do quadro contam
     */
    private function compareLinkedBoard(MondayImportClient $client, MondayConnection $connection, string $token, array $columns, string $mapKey, string $titlePrefix, string $label, int $metrics, ?callable $counts = null): void
    {
        $columnId = $connection->column_map[$mapKey] ?? collect($columns)->first(fn (array $column): bool => ($column['type'] ?? '') === 'board_relation'
            && str_starts_with(mb_strtolower(Str::ascii((string) $column['title'])), $titlePrefix))['id'] ?? null;
        $boardId = MondayItemMapper::linkedBoard($columns, is_string($columnId) ? $columnId : null);
        if ($boardId === null) {
            $this->report(self::FAIL, $label, "Quadro não encontrado (coluna {$mapKey} do quadro de Tarefas).");

            return;
        }
        $total = 0;
        foreach ($client->itemPages($token, $boardId) as $items) {
            $total += $counts === null ? count($items) : count(array_filter($items, $counts));
        }
        $this->compare($label, $metrics, $total);
    }

    /**
     * Ids dos cards ativos do quadro no Monday.
     *
     * @return list<string>
     */
    private function itemIds(MondayImportClient $client, string $token, string $boardId): array
    {
        $ids = [];
        foreach ($client->itemPages($token, $boardId) as $items) {
            foreach ($items as $item) {
                $ids[] = (string) $item['id'];
            }
        }

        return $ids;
    }

    /**
     * Tasks vindas do Monday que continuam ativas no Metrics (as que o items_page do Monday também lista).
     *
     * @return Builder<Task>
     */
    private function importedTasks(): Builder
    {
        return Task::query()->whereNotNull('monday_item_id')->whereNull('archived_at');
    }

    private function compare(string $label, int $metrics, int $monday): void
    {
        $difference = abs($metrics - $monday);
        $detail = "Metrics {$metrics}, Monday {$monday}";
        if ($difference === 0) {
            $this->report(self::OK, $label, $detail.'.');

            return;
        }
        $percent = $monday > 0 ? $difference / $monday * 100 : 100.0;
        $detail .= sprintf(' (diferença de %s%%, tolerância %s%%)', $this->percent($percent), $this->percent($this->tolerance));
        if ($percent <= $this->tolerance) {
            $this->report(self::OK, $label, $detail.'.');

            return;
        }
        $this->report(self::FAIL, $label, $detail.'. Rode php artisan metrics:import-monday de novo.');
    }

    private function report(string $status, string $item, string $detail): void
    {
        match ($status) {
            self::FAIL => $this->failures++,
            self::WARN => $this->warnings++,
            default => null,
        };
        $line = str_pad("[{$status}]", 8).' '.$item.': '.$detail;
        match ($status) {
            self::FAIL => $this->error($line),
            self::WARN => $this->warn($line),
            default => $this->info($line),
        };
    }

    private function percent(float $value): string
    {
        return str_replace('.', ',', (string) round($value, 1));
    }

    private function flag(string $key): string
    {
        return config($key) ? 'true' : 'false';
    }

    /**
     * @param  list<string>  $names
     */
    private function names(array $names): string
    {
        $shown = implode(', ', array_slice($names, 0, self::NAMES_SHOWN));

        return count($names) > self::NAMES_SHOWN ? $shown.' e mais '.(count($names) - self::NAMES_SHOWN) : $shown;
    }
}
