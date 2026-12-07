<?php

namespace App\Http\Controllers;

use App\Models\MondayActivityEvent;
use App\Models\MondayConnection;
use App\Models\User;
use App\Services\BurndownService;
use App\Services\CardAttachments;
use App\Services\ControlTowerService;
use App\Services\LegacyMondayItems;
use App\Services\MetricsPeopleSettings;
use App\Services\MondayActivityImporter;
use App\Services\MondayService;
use App\Services\MondaySnapshotService;
use App\Services\SprintReleaseService;
use App\Services\TaskSnapshotService;
use App\Support\SprintRules;
use App\Support\TeamRules;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use RuntimeException;

use function Illuminate\Support\defer;

class MondayController extends Controller
{
    /** Trava que limita a cópia do log de atividades a uma vez por hora. */
    private const ACTIVITY_IMPORT_KEY = 'monday-activity-import';

    private const FIELDS = [
        'Responsavel', 'Status', 'Prioridade', 'Tipo', 'EstH', 'RealH',
        'Epico', 'Sprint', 'Planejada', 'Retrabalho', 'BugProducao', 'ValorAgregado', 'RemainingH', 'Impedimento',
    ];

    public function config(): JsonResponse
    {
        $connection = MondayConnection::current();

        return response()->json([
            'tasksSource' => TaskSnapshotService::enabled() ? 'metrics' : 'monday',
            'boardId' => $connection->board_id,
            'roadmapBoardId' => $connection->roadmap_board_id,
            'backlogBoardId' => $connection->backlog_board_id,
            'map' => $connection->column_map ?? [],
            'refreshMinutes' => $connection->refresh_minutes,
            'hasToken' => filled($connection->token),
            'metrics' => $connection->metricSettings(),
            // Horas por pessoa e sprint do Capacity, para os gráficos por pessoa usarem a capacidade de cada um.
            'capacityOverrides' => (object) $connection->resolvedCapacityOverrides(),
        ]);
    }

    /**
     * Grava a capacidade padrão e os times. `team` lista só quem está em Full stack ou Projetos; quem fica de fora não
     * entra em nenhuma métrica por pessoa. Sem `team` ou `excludedPeople` na requisição, o valor salvo é mantido.
     */
    public function saveMetricSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'capacityHours' => ['required', 'numeric', 'between:0,200'],
            'excludedPeople' => ['sometimes', 'array', 'max:50'],
            'excludedPeople.*' => ['nullable', 'string', 'max:150'],
            'team' => ['sometimes', 'array', 'max:300'],
            'team.*.id' => ['required', 'string', 'regex:/^\d{1,20}$/', ...MetricsPeopleSettings::enabled() ? ['distinct', Rule::exists('users', 'id')] : []],
            'team.*.name' => [MetricsPeopleSettings::enabled() ? 'sometimes' : 'required', 'string', MetricsPeopleSettings::enabled() ? 'max:255' : 'max:150'],
            'team.*.group' => ['required', Rule::in(TeamRules::GROUPS)],
        ], [
            'team.*.group.in' => 'Escolha Full stack ou Projetos para cada pessoa classificada.',
            'team.*.id.exists' => 'Escolha uma pessoa cadastrada no Metrics.',
            'team.*.id.regex' => 'Confira as pessoas sem conta antes de salvar os times.',
        ]);
        $connection = MondayConnection::current();
        $current = $connection->metricSettings();
        $people = array_key_exists('excludedPeople', $data)
            ? array_values(array_unique(array_filter(array_map(fn (?string $name): string => trim((string) $name), $data['excludedPeople']), 'strlen')))
            : $current['excludedPeople'];
        $team = MetricsPeopleSettings::enabled() ? ($connection->metric_settings['team'] ?? []) : $current['team'];
        if (array_key_exists('team', $data)) {
            $team = [];
            $localNames = MetricsPeopleSettings::enabled() ? User::query()->whereIn('id', array_column($data['team'], 'id'))->pluck('name', 'id')->all() : [];
            foreach ($data['team'] as $member) {
                $name = MetricsPeopleSettings::enabled() ? $localNames[$member['id']] : trim($member['name']);
                $team[SprintRules::normalize($name)] = ['id' => $member['id'], 'name' => $name, 'group' => $member['group']];
            }
            $team = array_values($team);
        }
        $settings = $connection->metric_settings ?? [];
        $connection->metric_settings = [...$settings, 'capacityHours' => round((float) $data['capacityHours'], 2), 'excludedPeople' => $people, 'team' => $team,
            ...MetricsPeopleSettings::enabled() && array_key_exists('team', $data) ? ['peopleSource' => 'metrics'] : [],
        ];
        $connection->save();

        return response()->json(['saved' => true, 'metrics' => $connection->metricSettings()]);
    }

    /**
     * Usuários ativos do Monday, para classificar o time nas Configurações.
     */
    public function mondayUsers(MondayService $monday): JsonResponse
    {
        if (MetricsPeopleSettings::enabled()) {
            return response()->json(['users' => app(MetricsPeopleSettings::class)->people(), 'source' => 'metrics']);
        }

        return $this->attempt(fn (): array => ['users' => $monday->activeUsers($this->configuredConnection()->token)]);
    }

    public function capacity(): JsonResponse
    {
        return response()->json(['overrides' => MondayConnection::current()->resolvedCapacityOverrides()]);
    }

    public function supportReserves(): JsonResponse
    {
        return response()->json([
            'reserves' => MondayConnection::current()->forecast_settings['supportReserves'] ?? [],
            'defaultMinutes' => MondayConnection::DEFAULT_SUPPORT_RESERVE_MINUTES,
        ]);
    }

    public function saveSupportReserve(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sprint' => ['required', 'regex:/^[1-9]\d{0,5}$/'],
            'minutes' => ['required', 'integer', 'between:0,600000'],
        ]);
        $connectionId = MondayConnection::current()->id;
        $reserves = DB::transaction(function () use ($data, $connectionId): array {
            $connection = MondayConnection::query()->lockForUpdate()->findOrFail($connectionId);
            $settings = $connection->forecast_settings ?? [];
            $settings['supportReserves'][$data['sprint']] = (int) $data['minutes'];
            $connection->forecast_settings = $settings;
            $connection->save();

            return $settings['supportReserves'];
        });

        return response()->json(['saved' => true, 'reserves' => $reserves]);
    }

    public function boards(Request $request, MondayService $monday): JsonResponse
    {
        $request->validate(['token' => ['nullable', 'string', 'max:4096']]);

        return $this->attempt(fn () => ['boards' => $monday->boards($this->token($request))]);
    }

    public function inspect(Request $request, MondayService $monday): JsonResponse
    {
        $data = $request->validate([
            'boardId' => ['required', 'regex:/^\d+$/'],
            'token' => ['nullable', 'string', 'max:4096'],
        ]);

        return $this->attempt(function () use ($monday, $data, $request) {
            $board = $monday->board($this->token($request), $data['boardId']);

            return ['boardName' => $board['name'], 'columns' => $board['columns']];
        });
    }

    public function saveConfig(Request $request, MondayService $monday): JsonResponse
    {
        $data = $request->validate([
            'boardId' => ['required', 'regex:/^\d+$/'],
            'token' => ['nullable', 'string', 'max:4096'],
            'map' => ['required', 'array'],
            'refreshMinutes' => ['nullable', 'integer', Rule::in([0, 5, 10, 15, 30, 60])],
        ]);

        return $this->attempt(function () use ($monday, $data, $request) {
            $token = $this->token($request);
            $board = $monday->board($token, $data['boardId']);
            $validIds = array_column($board['columns'], 'id');
            $map = [];
            foreach (self::FIELDS as $field) {
                $value = (string) ($data['map'][$field] ?? '');
                if ($value !== '' && ! in_array($value, $validIds, true)) {
                    throw new RuntimeException("Coluna inválida para {$field}.");
                }
                $map[$field] = $value;
            }
            if ($map['Sprint'] === '') {
                throw new RuntimeException('Selecione a coluna Sprint.');
            }
            $connection = MondayConnection::current();
            $connection->board_id = $data['boardId'];
            $connection->column_map = $map;
            $connection->refresh_minutes = $data['refreshMinutes'] ?? $connection->refresh_minutes;
            if (filled($request->input('token'))) {
                $connection->token = $token;
            }
            $connection->save();
            Cache::forget(MondaySnapshotService::CACHE_KEY);

            return ['saved' => true, 'boardName' => $board['name'], 'refreshMinutes' => $connection->refresh_minutes];
        });
    }

    public function saveRefresh(Request $request): JsonResponse
    {
        $data = $request->validate(['refreshMinutes' => ['required', 'integer', Rule::in([0, 5, 10, 15, 30, 60])]]);
        $connection = MondayConnection::current();
        $connection->refresh_minutes = $data['refreshMinutes'];
        $connection->save();

        return response()->json(['saved' => true, 'refreshMinutes' => $connection->refresh_minutes]);
    }

    public function saveCapacity(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sprint' => ['required', 'regex:/^[1-9]\d{0,5}$/'],
            'developer' => ['required', 'string', 'max:150'],
            'minutes' => ['required', 'integer', 'between:0,12000'],
        ]);
        $connection = MondayConnection::current();
        $overrides = $connection->capacity_overrides ?? [];
        $overrides[$data['sprint'].'|'.trim($data['developer'])] = (int) $data['minutes'];
        $connection->capacity_overrides = $overrides;
        $connection->save();

        return response()->json(['saved' => true, 'overrides' => $overrides]);
    }

    /**
     * Cards do Monday para o dashboard. Sprints encerradas voltam ao estado do último dia, reconstituído pelo log de atividades.
     * Responde na hora com o último snapshot salvo; vencido, ele é atualizado depois da resposta e `refreshing` avisa a tela
     * para consultar de novo em seguida. Só "Atualizar dados agora" (force) espera o Monday.
     */
    public function sync(Request $request, MondaySnapshotService $snapshots, MondayActivityImporter $importer): JsonResponse
    {
        $data = $request->validate([
            'force' => ['nullable', 'boolean'],
            'bombeiro' => ['nullable', 'boolean'],
            'sprintPanel' => ['nullable', 'boolean'],
        ]);

        return $this->attempt(function () use ($snapshots, $importer, $data) {
            $connection = MondayConnection::current();
            $ttl = ! empty($data['bombeiro']) || ! empty($data['sprintPanel']) ? 60 : $this->ttl($connection);
            $snapshot = ! empty($data['force']) ? $snapshots->current($connection, $ttl, true) : $this->latestSnapshot($snapshots, $importer, $connection, $ttl);
            if ($snapshots->fetchedFresh) {
                $this->importActivityAfterResponse($importer, $connection);
            }

            return [
                ...$snapshots->withFrozenSprints($snapshot, $connection),
                // Sprints encerradas voltam com o status do último dia; a Visão 360° precisa do status de hoje de cada card.
                'liveStatus' => array_column(array_filter($snapshot['rows'] ?? [], fn (array $row): bool => ($row['Id'] ?? '') !== ''), 'Status', 'Id'),
                'refreshing' => $snapshots->stale,
            ];
        });
    }

    public function release(Request $request, MondaySnapshotService $snapshots, MondayActivityImporter $importer, SprintReleaseService $release): JsonResponse
    {
        $data = $request->validate(['sprint' => ['nullable', 'integer', 'between:1,999999']]);
        $snapshot = $this->sync($request, $snapshots, $importer);
        if ($snapshot->getStatusCode() !== 200) {
            return $snapshot;
        }
        $connection = MondayConnection::current();

        return response()->json($release->build($snapshot->getData(true), isset($data['sprint']) ? (int) $data['sprint'] : null, (string) $connection->token, (string) $connection->board_id));
    }

    /**
     * Torre de controle da sprint (atual, ou a informada).
     */
    public function controlTower(Request $request, MondaySnapshotService $snapshots, MondayActivityImporter $importer, ControlTowerService $tower): JsonResponse
    {
        $data = $request->validate(['sprint' => ['nullable', 'integer', 'between:1,999999']]);

        return $this->attempt(function () use ($snapshots, $importer, $tower, $data) {
            $connection = MondayConnection::current();
            $snapshot = $this->latestSnapshot($snapshots, $importer, $connection, $this->ttl($connection));
            if ($snapshots->fetchedFresh) {
                $this->importActivityAfterResponse($importer, $connection);
            }

            return $this->cachedBuild('control-tower', $snapshot, $connection, $data['sprint'] ?? null,
                fn (): array => $tower->build($snapshot, $connection, isset($data['sprint']) ? (int) $data['sprint'] : null));
        });
    }

    /**
     * Burndown da sprint (atual, ou a informada).
     */
    public function burndown(Request $request, MondaySnapshotService $snapshots, MondayActivityImporter $importer, BurndownService $burndown): JsonResponse
    {
        $data = $request->validate(['sprint' => ['nullable', 'integer', 'between:1,999999']]);

        return $this->attempt(function () use ($snapshots, $importer, $burndown, $data) {
            $connection = MondayConnection::current();
            $snapshot = $this->latestSnapshot($snapshots, $importer, $connection, $this->ttl($connection));
            if ($snapshots->fetchedFresh) {
                $this->importActivityAfterResponse($importer, $connection);
            }

            return $this->cachedBuild('burndown', $snapshot, $connection, $data['sprint'] ?? null,
                fn (): array => $burndown->build($snapshot, $connection, isset($data['sprint']) ? (int) $data['sprint'] : null));
        });
    }

    /**
     * Detalhe de um card (colunas, subitens e comentários), lido direto do Monday. Com as tasks próprias como fonte,
     * responde só o id da task do Metrics ligada ao card, para o modal abrir a task (sem consultar o Monday).
     */
    public function item(Request $request, string $item, MondayService $monday, LegacyMondayItems $legacy, CardAttachments $attachments): JsonResponse
    {
        if (LegacyMondayItems::active()) {
            $task = $legacy->find($item);
            if ($task === null) {
                return response()->json(['error' => 'Este card do Monday não tem task correspondente no Metrics.'], 404);
            }
            if ($request->user()->cannot('view', $task)) {
                return response()->json(['error' => 'Sem permissão para ver esta task.'], 403);
            }

            return response()->json(['taskId' => $task->id, 'source' => 'metrics']);
        }

        return $this->attempt(function () use ($request, $monday, $item, $attachments) {
            $connection = $this->configuredConnection();

            return [
                ...$attachments->addTo($monday->itemDetails($connection->token, $this->itemBoards($connection), $item), $item),
                'canUpdateItems' => $request->user()->can('update-items'),
                // O limite real de cada anexo é o menor entre o do PHP (upload e POST) e os 50 MB aceitos pela rota.
                'maxUploadBytes' => (int) min(UploadedFile::getMaxFilesize(), 50 * 1024 * 1024),
            ];
        });
    }

    /**
     * Histórico de alterações do card, lido do log de atividades do Monday.
     */
    public function itemActivity(string $item, MondayService $monday): JsonResponse
    {
        if (LegacyMondayItems::active()) {
            return response()->json(['activity' => []]);
        }

        return $this->attempt(function () use ($monday, $item) {
            $connection = $this->configuredConnection();

            return ['activity' => $monday->itemActivity($connection->token, array_keys($this->itemBoards($connection)), $item)];
        });
    }

    /**
     * Altera o status do card no Monday. A ação fica registrada no Monday em nome do dono do token e no log da aplicação com o usuário do dashboard.
     */
    public function changeItemStatus(Request $request, string $item, MondayService $monday, MondaySnapshotService $snapshots, LegacyMondayItems $legacy): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'string', 'max:255']]);
        if (LegacyMondayItems::active()) {
            $legacy->changeStatus($item, $data['status'], $request->user());

            return response()->json(['saved' => true, 'status' => $data['status']]);
        }

        return $this->attempt(function () use ($request, $monday, $snapshots, $item, $data) {
            $connection = $this->configuredConnection();
            $monday->changeStatus($connection->token, $this->itemBoards($connection), $item, $data['status']);
            $snapshots->markStale();
            Log::info('Status de card alterado pelo dashboard.', ['item' => $item, 'status' => $data['status'], 'user' => $request->user()->email]);

            return ['saved' => true, 'status' => $data['status']];
        });
    }

    /**
     * Altera um campo do card (ou o nome) pelo detalhe do card. Grava direto no Monday; a ação fica no log da aplicação
     * com o usuário do dashboard.
     */
    public function changeItemColumn(Request $request, string $item, MondayService $monday, MondaySnapshotService $snapshots): JsonResponse
    {
        $data = $request->validate([
            'column' => ['required', 'string', 'regex:/^[A-Za-z0-9_]{1,100}$/'],
            'value' => ['present'],
        ], ['column.required' => 'Informe o campo a alterar.']);
        if (LegacyMondayItems::active()) {
            return $this->ownTaskOnly();
        }

        return $this->attempt(function () use ($request, $monday, $snapshots, $item, $data) {
            $connection = $this->configuredConnection();
            $monday->changeItemColumn($connection->token, $this->itemBoards($connection), $item, $data['column'], $data['value']);
            $snapshots->markStale();
            Log::info('Campo de card alterado pelo dashboard.', ['item' => $item, 'column' => $data['column'], 'user' => $request->user()->email]);

            return ['saved' => true];
        });
    }

    /**
     * Opções de um campo de Pessoas ou de Conectar quadros (Sprint, Épico) do card, para o editor do detalhe.
     */
    public function itemColumnOptions(string $item, string $column, MondayService $monday): JsonResponse
    {
        if (LegacyMondayItems::active()) {
            return $this->ownTaskOnly();
        }

        return $this->attempt(function () use ($monday, $item, $column) {
            $connection = $this->configuredConnection();

            return ['options' => $monday->columnOptions($connection->token, $this->itemBoards($connection), $item, $column)];
        });
    }

    /**
     * Alteração em massa da tela Tarefas: o mesmo Status, Prioridade ou Cliente em vários cards. Responde quais foram
     * alterados e o motivo de cada recusa; a ação fica no log da aplicação com o usuário do dashboard.
     */
    public function changeItems(Request $request, MondayService $monday, MondaySnapshotService $snapshots, LegacyMondayItems $legacy): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*' => ['required', 'string', 'regex:/^\d+$/', 'distinct'],
            'field' => ['required', Rule::in(['Status', 'Prioridade', 'Cliente'])],
            'value' => ['required', 'string', 'max:255'],
        ], [
            'items.required' => 'Selecione pelo menos um item.',
            'items.max' => 'Altere no máximo 200 itens por vez.',
            'value.required' => 'Informe o novo valor.',
        ]);
        if (LegacyMondayItems::active()) {
            $result = $legacy->changeField($data['items'], $data['field'], $data['value'], $request->user());
            Log::info('Alteração em massa pelo dashboard.', [
                'field' => $data['field'], 'value' => $data['value'], 'updated' => $result['updated'], 'failed' => $result['failed'], 'user' => $request->user()->email,
            ]);

            return response()->json(['field' => $data['field'], 'value' => $data['value'], ...$result]);
        }

        return $this->attempt(function () use ($request, $monday, $snapshots, $data) {
            $connection = $this->configuredConnection();
            // Só o quadro de tarefas tem colunas mapeadas; nos quadros do Roadmap e do Backlog elas são reconhecidas pelo título.
            $boards = array_fill_keys(array_keys($this->itemBoards($connection)), []);
            $boards[(string) $connection->board_id] = array_filter(array_intersect_key($connection->column_map ?? [], array_flip(['Status', 'Prioridade', 'Cliente'])));
            $result = $monday->changeItemsField($connection->token, $boards, $data['items'], $data['field'], $data['value']);
            if ($result['updated']) {
                $snapshots->markStale();
            }
            Log::info('Alteração em massa pelo dashboard.', [
                'field' => $data['field'], 'value' => $data['value'], 'updated' => $result['updated'], 'failed' => $result['failed'], 'user' => $request->user()->email,
            ]);

            return ['field' => $data['field'], 'value' => $data['value'], ...$result];
        });
    }

    /**
     * Comenta no card do Monday (ex.: resultado de QA). Sem texto, só é aceito quando há anexos a enviar em seguida.
     */
    public function postItemComment(Request $request, string $item, MondayService $monday): JsonResponse
    {
        $request->validate([
            'text' => ['nullable', 'string', 'max:20000', Rule::requiredIf(! $request->boolean('hasAttachments'))],
            'hasAttachments' => ['nullable', 'boolean'],
        ], [
            'text.required' => 'Escreva um comentário ou anexe pelo menos um arquivo.',
            'text.max' => 'O comentário deve ter no máximo 20.000 caracteres.',
        ]);
        if (LegacyMondayItems::active()) {
            return $this->ownTaskOnly();
        }

        return $this->attempt(function () use ($request, $monday, $item) {
            $connection = $this->configuredConnection();
            $updateId = $monday->postComment($connection->token, array_keys($this->itemBoards($connection)), $item, trim((string) $request->input('text')), $request->user()->name);
            Log::info('Comentário publicado pelo dashboard.', ['item' => $item, 'update' => $updateId, 'user' => $request->user()->email]);

            return ['saved' => true, 'updateId' => $updateId];
        });
    }

    /**
     * Anexa um arquivo (ex.: evidência de teste) a um comentário do card. Um arquivo por requisição, para caber no limite de upload do servidor.
     */
    public function attachItemCommentFile(Request $request, string $item, string $update, MondayService $monday, CardAttachments $attachments): JsonResponse
    {
        if (LegacyMondayItems::active()) {
            return $this->ownTaskOnly();
        }
        $request->validate(['file' => ['required', 'file', 'max:51200']], [
            'file.required' => 'Selecione um arquivo.',
            'file.file' => 'O servidor não recebeu o arquivo; ele pode ser maior que o limite de upload configurado no PHP.',
            'file.uploaded' => 'O servidor não recebeu o arquivo; ele pode ser maior que o limite de upload configurado no PHP.',
            'file.max' => 'Cada arquivo deve ter no máximo 50 MB.',
        ]);

        return $this->attempt(function () use ($request, $monday, $attachments, $item, $update) {
            $connection = $this->configuredConnection();
            try {
                $monday->ensureCommentOfItem($connection->token, array_keys($this->itemBoards($connection)), $item, $update);
                $attachments->store($request->file('file'), $item, $update, $request->user());
            } catch (RuntimeException $exception) {
                Log::warning('Anexo recusado ao enviar pelo dashboard.', ['item' => $item, 'update' => $update, 'file' => $request->file('file')->getClientOriginalName(), 'error' => $exception->getMessage()]);

                throw $exception;
            }

            return ['saved' => true];
        });
    }

    /**
     * Quadro de uma aba da tela Tarefas (Roadmap ou Backlog), com a mesma regra das tarefas: o cache salvo na hora e,
     * vencido, atualizado depois da resposta (`refreshing`). Com force, espera o Monday.
     */
    public function boardTab(Request $request, string $tab, MondaySnapshotService $snapshots): JsonResponse
    {
        $data = $request->validate(['force' => ['nullable', 'boolean']]);

        return $this->attempt(function () use ($snapshots, $data, $tab): array {
            $connection = TaskSnapshotService::enabled() ? MondayConnection::current() : $this->configuredConnection();
            $ttl = $this->ttl($connection);
            $board = $snapshots->boardTab($connection, $tab, $ttl, ! empty($data['force']));
            $refreshing = $snapshots->stale;
            if ($refreshing) {
                defer(function () use ($snapshots, $connection, $tab, $ttl): void {
                    try {
                        $snapshots->refreshBoardTabInBackground($connection, $tab, $ttl);
                    } catch (ConnectionException|RuntimeException $exception) {
                        report($exception);
                    }
                });
            }

            return $board['configured'] ? [...$board, 'refreshing' => $refreshing] : $board;
        });
    }

    /**
     * Grava os quadros das abas Roadmap e Backlog, conferindo antes que o token consegue lê-los. Vazio desliga a aba.
     */
    public function saveBoardTabs(Request $request, MondayService $monday): JsonResponse
    {
        $data = $request->validate([
            'roadmapBoardId' => ['nullable', 'regex:/^\d+$/'],
            'backlogBoardId' => ['nullable', 'regex:/^\d+$/'],
        ], [
            'roadmapBoardId.regex' => 'Informe o ID numérico do quadro do Roadmap (o número no link do quadro).',
            'backlogBoardId.regex' => 'Informe o ID numérico do quadro do Backlog (o número no link do quadro).',
        ]);

        return $this->attempt(function () use ($monday, $data): array {
            $connection = $this->configuredConnection();
            $names = [];
            foreach (MondaySnapshotService::BOARD_TABS as $tab => $column) {
                $boardId = (string) ($data[$tab.'BoardId'] ?? '');
                $names[$tab] = $boardId === '' ? null : $monday->board($connection->token, $boardId)['name'];
                $connection->{$column} = $boardId === '' ? null : $boardId;
                Cache::forget(MondaySnapshotService::BOARD_TAB_CACHE.$tab);
            }
            $connection->save();

            return ['saved' => true, 'roadmapBoardId' => $connection->roadmap_board_id, 'backlogBoardId' => $connection->backlog_board_id, 'boardNames' => $names];
        });
    }

    /**
     * @return array<string, ?string>
     */
    private function itemBoards(MondayConnection $connection): array
    {
        return $connection->itemBoards();
    }

    /**
     * Edição do card do Monday recusada com as tasks próprias como fonte: a task é editada pelo modal do Metrics.
     */
    private function ownTaskOnly(): JsonResponse
    {
        return response()->json(['error' => 'As tasks são do Metrics: abra a task para editar, comentar ou anexar.'], 422);
    }

    private function configuredConnection(): MondayConnection
    {
        $connection = MondayConnection::current();
        if (blank($connection->token) || blank($connection->board_id)) {
            throw new RuntimeException('Integração com o Monday não configurada.');
        }

        return $connection;
    }

    /**
     * Torre de controle e Burndown reconstituem a sprint pelo log de atividades (cerca de 1 segundo). O resultado vale
     * enquanto não mudam o snapshot, o log copiado e o dia; os 5 minutos de validade limitam o que depende da hora atual
     * (ex.: idade dos tickets de suporte em aberto).
     *
     * @param  callable(): array<string, mixed>  $build
     * @return array<string, mixed>
     */
    private function cachedBuild(string $screen, array $snapshot, MondayConnection $connection, mixed $sprint, callable $build): array
    {
        if (($snapshot['source'] ?? '') === 'metrics') {
            return $build();
        }
        $events = MondayActivityEvent::query()->where('board_id', (string) $connection->board_id)->selectRaw('count(*) as total, max(id) as last')->first();
        $key = implode(':', [$screen, $sprint ?? 'atual', $snapshot['syncedAt'] ?? '', $events?->total, $events?->last, SprintRules::today()]);

        return Cache::remember('screen-'.sha1($key), 300, $build);
    }

    /** Idade máxima do cache antes de atualizar: o intervalo das Configurações (desligado vale 1 minuto). */
    private function ttl(MondayConnection $connection): int
    {
        return $connection->refresh_minutes === 0 ? 60 : $connection->refresh_minutes * 60;
    }

    /**
     * Último snapshot salvo para as telas, sem esperar o Monday. Vencido, é atualizado depois da resposta (uma busca por
     * vez); com dados novos, as sprints encerradas já ficam congeladas para a próxima tela e o log de atividades é copiado.
     *
     * @return array<string, mixed>
     */
    private function latestSnapshot(MondaySnapshotService $snapshots, MondayActivityImporter $importer, MondayConnection $connection, int $ttl): array
    {
        $snapshot = $snapshots->latest($connection, $ttl);
        if ($snapshots->stale) {
            defer(function () use ($snapshots, $importer, $connection, $ttl): void {
                try {
                    $fresh = $snapshots->refreshInBackground($connection, $ttl);
                    if ($fresh !== null) {
                        $snapshots->withFrozenSprints($fresh, $connection);
                        $this->importActivityHourly($importer, $connection);
                    }
                } catch (ConnectionException|RuntimeException $exception) {
                    report($exception);
                }
            });
        }

        return $snapshot;
    }

    /**
     * Sem servidor com agendador, o uso do dashboard mantém a cópia do histórico em dia.
     * Roda após a resposta e no máximo uma vez por hora; uma falha não afeta o sync.
     */
    private function importActivityAfterResponse(MondayActivityImporter $importer, MondayConnection $connection): void
    {
        defer(fn () => $this->importActivityHourly($importer, $connection));
    }

    /** Copia o log de atividades no máximo uma vez por hora; uma falha libera a próxima tentativa. */
    private function importActivityHourly(MondayActivityImporter $importer, MondayConnection $connection): void
    {
        if (! Cache::add(self::ACTIVITY_IMPORT_KEY, true, 3600)) {
            return;
        }
        try {
            $importer->import($connection);
        } catch (ConnectionException|RuntimeException $exception) {
            Cache::forget(self::ACTIVITY_IMPORT_KEY);
            report($exception);
        }
    }

    private function token(Request $request): string
    {
        $token = (string) ($request->input('token') ?: MondayConnection::current()->token);
        if ($token === '') {
            throw new RuntimeException('Informe o token da API.');
        }

        return $token;
    }

    private function attempt(callable $callback): JsonResponse
    {
        try {
            return response()->json($callback());
        } catch (RuntimeException $exception) {
            return response()->json(['error' => $exception->getMessage()], 422);
        }
    }
}
