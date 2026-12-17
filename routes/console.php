<?php

use App\Models\McpAuditLog;
use App\Models\MondayConnection;
use App\Models\PassportKey;
use App\Models\ReleaseSummary;
use App\Models\Task;
use App\Models\User;
use App\Notifications\DailyDigestNotification;
use App\Services\BombeiroNotifier;
use App\Services\CeremonyActionNotifier;
use App\Services\DailyDigestBuilder;
use App\Services\MondayActivityImporter;
use App\Services\MondayImport\ImportOptions;
use App\Services\MondayImport\MondayTaskImporter;
use App\Services\MondayMirror;
use App\Services\MondaySnapshotService;
use App\Services\SprintReleaseService;
use App\Services\TaskFieldOptionSync;
use App\Services\TaskNotifier;
use App\Support\DarkThemeStylesheet;
use App\Support\NotificationPreferences;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('app:create-admin {email} {name}', function (string $email, string $name) {
    if (User::where('email', $email)->exists()) {
        $this->error('Já existe um usuário com esse e-mail.');

        return 1;
    }
    $password = $this->secret('Senha (mínimo 10 caracteres)');
    $confirmation = $this->secret('Repita a senha');
    if (! $password || strlen($password) < 10 || $password !== $confirmation) {
        $this->error('A senha precisa ter ao menos 10 caracteres e coincidir com a confirmação.');

        return 1;
    }
    User::create(['name' => $name, 'email' => $email, 'password' => $password]);
    $this->info('Usuário criado.');

    return 0;
})->purpose('Cria um usuário inicial do dashboard');

Artisan::command('theme:dark', function (DarkThemeStylesheet $stylesheet) {
    $this->info('Tema escuro gerado em '.$stylesheet->write().'.');
})->purpose('Gera o public/dark-theme.css a partir dos estilos do dashboard. Rode sempre que mudar um CSS.');

Artisan::command('monday:import-activity', function (MondayActivityImporter $importer) {
    $connection = MondayConnection::current();
    if ($connection->board_id === '' || ! $connection->token) {
        $this->warn('Monday não configurado: nada a copiar.');

        return 0;
    }
    try {
        $result = $importer->import($connection);
    } catch (ConnectionException|RuntimeException $exception) {
        report($exception);
        $this->error('Falha ao copiar o log de atividades: '.$exception->getMessage());

        return 1;
    }
    $this->info("{$result['imported']} evento(s) novo(s) copiado(s) do Monday.");

    return 0;
})->purpose('Copia o log de atividades do Monday para preservar o histórico das sprints');

Artisan::command('monday:refresh', function (MondaySnapshotService $snapshots, MondayActivityImporter $importer, BombeiroNotifier $notifier, TaskNotifier $taskNotifier) {
    $connection = MondayConnection::current();
    if ($connection->board_id === '' || ! $connection->token) {
        $this->warn('Monday não configurado: nada a atualizar.');

        return 0;
    }
    // Com as tasks próprias do Metrics como fonte, o log de atividades do Monday não é mais copiado.
    $ownTasks = config('metrics.tasks_source') === 'metrics';
    try {
        $snapshot = $snapshots->current($connection, 0, true);
        $imported = $ownTasks ? ['imported' => 0] : $importer->import($connection);
        $snapshots->withFrozenSprints($snapshot, $connection);
    } catch (ConnectionException|RuntimeException $exception) {
        report($exception);
        $this->error('Falha ao atualizar os dados do Monday: '.$exception->getMessage());

        return 1;
    }
    $this->info(count($snapshot['rows'])." registro(s) atualizados e {$imported['imported']} evento(s) novo(s) copiado(s).");
    if ($ownTasks) {
        // Os avisos das tasks próprias (sininho, e-mail e canal do Bombeiro) saem na hora pelo OwnTaskNotifier; o log e
        // os comentários do Monday não são mais consultados.
        $this->warn('Tasks próprias do Metrics ligadas (METRICS_TASKS_SOURCE=metrics): o log de atividades e os comentários do Monday não foram consultados.');

        return 0;
    }
    // Com o log em dia, as mudanças de status dos cards de Suporte vão para o canal do Bombeiro.
    $notified = $notifier->statusChanges($connection, $snapshot);
    if ($notified > 0) {
        $this->info("{$notified} mudança(s) de status avisada(s) no canal do Bombeiro.");
    }
    // Mudanças e comentários das tasks viram avisos no sininho e por e-mail, conforme as preferências de cada pessoa.
    try {
        $sent = $taskNotifier->run($connection, $snapshot);
        if ($sent['platform'] + $sent['emails'] > 0) {
            $this->info("{$sent['platform']} aviso(s) no sininho e {$sent['emails']} e-mail(s) de notificação.");
        }
    } catch (Throwable $exception) {
        report($exception);
        $this->error('Falha ao gerar as notificações das tasks: '.$exception->getMessage());
    }
    // Os quadros das abas Roadmap e Backlog (e da Visão 360°) também ficam prontos, para as telas não esperarem o Monday.
    foreach (array_keys(MondaySnapshotService::BOARD_TABS) as $tab) {
        try {
            $snapshots->boardTab($connection, $tab, 0, true);
        } catch (ConnectionException|RuntimeException $exception) {
            report($exception);
            $this->error("Falha ao atualizar o quadro da aba {$tab}: ".$exception->getMessage());
        }
    }

    return 0;
})->purpose('Atualiza os cards e os quadros das abas do Monday, copia o log de atividades e avisa o canal do Bombeiro, sem depender do dashboard aberto');

// Só com o Monday como fonte: com as tasks do Metrics, nada é puxado do Monday sozinho (só a sincronização final, pedida nas Configurações).
Schedule::command('monday:refresh')->everyFifteenMinutes()->withoutOverlapping(30)
    ->when(fn (): bool => config('metrics.tasks_source') !== 'metrics');

Artisan::command('notifications:digest', function (MondaySnapshotService $snapshots, DailyDigestBuilder $builder) {
    $now = now(NotificationPreferences::TIMEZONE);
    if ($now->isWeekend()) {
        return 0;
    }
    $today = $now->copy()->startOfDay();
    $users = User::query()->get()->filter(function (User $user) use ($now, $today): bool {
        $preferences = $user->notificationPreferences();

        return $preferences->wantsDigest() && $now->hour >= $preferences->digestHour
            && ($preferences->lastDigestAt === null || $preferences->lastDigestAt->lessThan($today));
    });
    if ($users->isEmpty()) {
        return 0;
    }
    // Sem o Monday configurado (ou com as tasks próprias como fonte), o resumo sai só com as tasks próprias do Metrics e
    // as ações da Daily e da Retro, sem consultar o Monday.
    $connection = MondayConnection::current();
    $connected = config('metrics.tasks_source') !== 'metrics' && $connection->board_id !== '' && filled($connection->token);
    [$start, $end] = DailyDigestBuilder::period($today);
    try {
        $digests = $builder->build($connected ? $connection : null, $users, $start, $end, $connected ? $snapshots->current($connection, 900) : []);
    } catch (ConnectionException|RuntimeException $exception) {
        report($exception);
        $this->error('Falha ao montar o resumo diário: '.$exception->getMessage());

        return 1;
    }
    $sent = 0;
    foreach ($users as $user) {
        // Marcado mesmo sem nada a enviar: o resumo do dia já foi avaliado e não sai de novo na próxima hora.
        $user->saveNotificationPreferences($user->notificationPreferences()->with(['last_digest_at' => now()->toIso8601String()]));
        if ($digests[$user->getKey()] ?? null) {
            $user->notify(new DailyDigestNotification($digests[$user->getKey()]));
            $sent++;
        }
    }
    $this->info("{$sent} resumo(s) diário(s) enviado(s).");

    return 0;
})->purpose('Envia o resumo diário por e-mail para quem escolheu essa frequência, no horário de cada pessoa');

Artisan::command('notifications:ceremony-due', function (CeremonyActionNotifier $notifier) {
    $this->info($notifier->dueReminders().' lembrete(s) de prazo das ações da Retro.');
})->purpose('Avisa os responsáveis pelas ações abertas da Retro que vencem amanhã ou hoje');

Artisan::command('notifications:prune', function () {
    $deleted = DatabaseNotification::query()->whereNotNull('read_at')->where('read_at', '<', now()->subDays(30))->delete()
        + DatabaseNotification::query()->whereNull('read_at')->where('created_at', '<', now()->subDays(90))->delete();
    $this->info("{$deleted} notificação(ões) antiga(s) apagada(s).");
})->purpose('Apaga as notificações lidas há mais de 30 dias e as não lidas há mais de 90');

Schedule::command('notifications:prune')->daily();
// Resumo diário: confere a cada hora, nos dias úteis, quem chegou no horário escolhido.
Schedule::command('notifications:digest')->hourly()->weekdays()->timezone(NotificationPreferences::TIMEZONE)->withoutOverlapping(30);
Schedule::command('notifications:ceremony-due')->dailyAt('08:00')->timezone(NotificationPreferences::TIMEZONE);

// Auditoria do MCP: guarda 90 dias de chamadas.
Schedule::command('model:prune', ['--model' => [McpAuditLog::class]])->daily();

Artisan::command('mcp:rotate-keys {--force : Não pede confirmação}', function () {
    if (! $this->option('force') && ! $this->confirm('Trocar as chaves invalida todos os tokens: as ferramentas de IA precisarão de nova autorização. Continuar?')) {
        return 1;
    }
    PassportKey::generate();
    $this->info('Chaves do OAuth trocadas. As ferramentas de IA conectadas pedirão nova autorização.');

    return 0;
})->purpose('Gera um novo par de chaves para assinar os tokens do OAuth do MCP');

Artisan::command('release:summaries-export {sprint : Número da sprint} {--all : Inclui também os cards que já têm descrição}', function (MondaySnapshotService $snapshots, SprintReleaseService $release, int $sprint) {
    $connection = MondayConnection::current();
    try {
        $snapshot = $snapshots->withFrozenSprints($snapshots->current($connection, 300), $connection);
        $pending = $release->pendingSummaries($snapshot, $sprint, (string) $connection->token, (string) $connection->board_id, (bool) $this->option('all'));
    } catch (ConnectionException|RuntimeException $exception) {
        $this->error('Falha ao consultar o Monday: '.$exception->getMessage());

        return 1;
    }
    $path = "release-summaries/sprint-{$sprint}.json";
    Storage::disk('local')->put($path, json_encode(['sprint' => $sprint, 'items' => $pending], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $this->info(count($pending).' card(s) para resumir em '.Storage::disk('local')->path($path));

    return 0;
})->purpose('Exporta os cards implementados da sprint que precisam de resumo de release');

Artisan::command('release:summaries-import {file : Arquivo JSON com {"items": [{"id", "hash", "summary"}]}}', function (string $file) {
    $path = is_file($file) ? $file : Storage::disk('local')->path($file);
    $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    if (! is_array($data)) {
        $this->error("Arquivo inválido ou não encontrado: {$file}");

        return 1;
    }
    $validator = Validator::make($data, [
        'items' => ['required', 'array', 'min:1'],
        'items.*.id' => ['required', 'string', 'regex:/^\d{1,32}$/'],
        'items.*.hash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        'items.*.summary' => ['required', 'string', 'min:20', 'max:400', 'not_regex:/https?:|www\.|@\S+\.\S+/i'],
    ]);
    if ($validator->fails()) {
        foreach ($validator->errors()->all() as $message) {
            $this->error($message);
        }

        return 1;
    }
    foreach ($validator->validated()['items'] as $item) {
        ReleaseSummary::query()->updateOrCreate(['item_id' => $item['id']], ['summary' => trim($item['summary']), 'source_hash' => $item['hash'], 'generated_by' => 'claude-code']);
    }
    $this->info(count($data['items']).' resumo(s) gravado(s).');

    return 0;
})->purpose('Grava os resumos de release escritos para os cards exportados');

Artisan::command('monday:sync-field-options', function (TaskFieldOptionSync $sync) {
    $connection = MondayConnection::current();
    if (! $connection->token) {
        $this->warn('Monday não configurado: nada a copiar.');

        return 0;
    }
    try {
        $result = $sync->sync($connection);
    } catch (ConnectionException|RuntimeException $exception) {
        report($exception);
        $this->error('Falha ao ler as opções do Monday: '.$exception->getMessage());

        return 1;
    }
    foreach ($sync->skipped as $board) {
        $this->warn("{$board}: quadro excluído no Monday; as opções já copiadas continuam no Metrics.");
    }
    foreach ($result as $board => $fields) {
        $this->info("{$board}: ".collect($fields)->map(fn (int $total, string $field): string => "{$field} {$total}")->implode(', ').' opção(ões).');
    }

    return 0;
})->purpose('Copia do Monday as opções de status, tipo e prioridade dos quadros Funil, Backlog e Tarefas para as tasks do Metrics (só leitura no Monday)');

Artisan::command('metrics:sync-options', function (MondayTaskImporter $importer, TaskFieldOptionSync $fieldOptions) {
    $connection = MondayConnection::current();
    if (! $connection->token) {
        $this->warn('Monday não configurado: nada a copiar.');

        return 0;
    }
    $report = $importer->run($connection, new ImportOptions(steps: ['column-options']));
    foreach ($report->messages as $message) {
        $this->warn($message);
    }
    $columns = $report->counts()['columns'] ?? ['created' => 0, 'updated' => 0, 'errors' => 0];
    $this->info("Colunas personalizadas: {$columns['created']} criada(s), {$columns['updated']} atualizada(s), {$columns['errors']} erro(s).");
    try {
        foreach ($fieldOptions->sync($connection) as $board => $fields) {
            $this->info("{$board}: ".collect($fields)->map(fn (int $total, string $field): string => "{$field} {$total}")->implode(', ').' opção(ões).');
        }
        foreach ($fieldOptions->skipped as $board) {
            $this->warn("{$board}: quadro excluído no Monday; as opções já copiadas continuam no Metrics.");
        }
    } catch (ConnectionException|RuntimeException $exception) {
        report($exception);
        $this->error('Falha ao ler as opções de status, tipo e prioridade: '.$exception->getMessage());

        return 1;
    }

    return $report->hasErrors() ? 1 : 0;
})->purpose('Recarrega do Monday só as colunas e as opções dos campos de seleção dos quadros (só leitura no Monday), sem importar cards');

Artisan::command('metrics:mirror-retry {--failed : Só as pendências que já falharam}', function (MondayMirror $mirror) {
    if (! $mirror->enabled()) {
        $this->warn('Espelho no Monday desligado (METRICS_MIRROR_TO_MONDAY): nada a reenviar.');

        return 0;
    }
    $sent = $failed = 0;
    foreach ($mirror->pendingTaskIds((bool) $this->option('failed')) as $taskId) {
        $task = Task::withTrashed()->find($taskId);
        if ($task === null) {
            continue;
        }
        try {
            $mirror->push($task);
            $sent++;
        } catch (Throwable $exception) {
            $failed++;
            $this->error("Task {$taskId}: {$exception->getMessage()}");
        }
    }
    $this->info("{$sent} task(s) espelhada(s) no Monday e {$failed} com falha.");

    return $failed > 0 ? 1 : 0;
})->purpose('Reenvia ao Monday as pendências do espelho das tasks (as que falharam ou ficaram na fila)');

// O reenvio roda sem worker da fila; desligado, o comando só avisa e sai.
Schedule::command('metrics:mirror-retry')->everyFifteenMinutes()->withoutOverlapping(30);

// Convivência: traz do Monday o que mudou nas tasks. Só roda com METRICS_PULL_FROM_MONDAY ligado e o Monday como fonte.
Schedule::command('metrics:pull-monday')->everyFifteenMinutes()->withoutOverlapping(30)
    ->when(fn (): bool => (bool) config('metrics.pull_from_monday') && config('metrics.tasks_source') !== 'metrics');

// Sincronização final com o Monday: o botão das Configurações só registra o pedido; produção não tem worker da fila, então o
// agendador confere a cada minuto e roda o pedido pendente (o próprio comando trava para não rodar duas vezes).
Schedule::command('metrics:final-sync --pending')->everyMinute()->withoutOverlapping(240);

// Automações dos quadros com o gatilho "a data chegar": uma vez por dia, de manhã em São Paulo.
Schedule::command('metrics:board-automations-daily')->dailyAt('07:00')->timezone(NotificationPreferences::TIMEZONE)->withoutOverlapping(30);
