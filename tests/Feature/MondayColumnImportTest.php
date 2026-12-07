<?php

namespace Tests\Feature;

use App\BoardColumnType;
use App\Models\BoardColumn;
use App\Models\MondayConnection;
use App\Models\Task;
use App\Models\TaskCustomValue;
use App\Models\TaskEvent;
use App\Models\User;
use App\Screen;
use App\Services\BoardColumns;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MondayColumnImportTest extends TestCase
{
    use RefreshDatabase;

    private const TASKS_BOARD = '100';

    private string $origin = 'Cliente';

    protected function setUp(): void
    {
        parent::setUp();
        MondayConnection::current()->forceFill(['board_id' => self::TASKS_BOARD, 'token' => 'token-secreto', 'column_map' => ['Status' => 'task_status', 'Responsavel' => 'task_owner']])->save();
        Http::preventStrayRequests();
        Http::fake(['api.monday.com/v2' => fn (Request $request) => $this->monday($request)]);
    }

    public function test_imports_every_monday_column_and_fills_custom_values_of_imported_tasks(): void
    {
        $ana = User::factory()->create(['name' => 'Ana Souza', 'monday_user_id' => '77']);
        $task = Task::factory()->create(['board' => TaskBoard::Tasks, 'monday_item_id' => '1001']);

        $this->artisan('metrics:import-columns')
            ->expectsOutputToContain('Coluna "Evidências" (file) do quadro Tarefas não vira coluna')
            ->assertSuccessful();

        $columns = BoardColumn::query()->where('board', 'tarefas')->get()->keyBy('key');
        $this->assertSame(['Situação', 'task_status', 20], [$columns['status']->label, $columns['status']->monday_column_id, $columns['status']->position]);
        $this->assertSame(['Resp.', 'task_owner'], [$columns['assignees']->label, $columns['assignees']->monday_column_id]);
        $this->assertTrue($columns['status']->is_system);
        $this->assertSame([BoardColumnType::Status, [['label' => 'Cliente', 'color' => '#00c875'], ['label' => 'Interno', 'color' => '#579bfc']]], [$columns['origem']->type, $columns['origem']->options()]);
        $this->assertSame([
            'origem' => 'status', 'publico_alvo' => 'tags', 'solicitante' => 'text', 'solucao_proposta' => 'long_text', 'esforco' => 'number',
            'entrega' => 'date', 'revisores' => 'people', 'aprovado' => 'checkbox', 'site' => 'link', 'contato' => 'email', 'fone' => 'phone',
            'periodo' => 'timeline', 'espelho' => 'text',
        ], $columns->where('is_system', false)->sortBy('position')->map(fn (BoardColumn $column): string => $column->type->value)->all());
        $this->assertFalse($columns->contains('monday_column_id', 'files'));

        $this->assertSame([
            'origem' => 'Cliente', 'publico_alvo' => ['Revendas', 'Filiais'], 'solicitante' => 'Carlos', 'solucao_proposta' => 'Mostrar no mapa',
            'esforco' => 5, 'entrega' => '2026-12-20', 'revisores' => [$ana->id], 'aprovado' => true, 'site' => 'https://yuv.com.br',
            'contato' => 'ana@yuv.com.br', 'fone' => '+5511999990000', 'periodo' => ['from' => '2026-12-01', 'to' => '2026-12-10'], 'espelho' => 'Sprint 19',
        ], TaskCustomValue::query()->where('task_id', $task->id)->with('column')->get()->mapWithKeys(fn (TaskCustomValue $value): array => [$value->column->key => $value->value])->all());

        $events = $task->events()->where('field', 'like', 'custom:%')->get();
        $this->assertSame([
            ['custom:origem', 'Interno', 'Cliente', $ana->id, 'import'],
            ['custom:publico_alvo', ['Revendas'], ['Revendas', 'Filiais'], $ana->id, 'import'],
        ], $events->map(fn (TaskEvent $event): array => [$event->field, $event->from_value, $event->to_value, $event->user_id, $event->source])->all());

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create());
        $history = collect($this->getJson("/api/tasks/{$task->id}")->assertOk()->assertJsonPath('task.custom.origem', 'Cliente')->json('task.history'))->keyBy('field');
        $this->assertSame(['Origem', 'Público alvo'], [$history['custom:origem']['label'], $history['custom:publico_alvo']['label']]);
        Http::assertNotSent(fn (Request $request): bool => str_contains((string) ($request->data()['query'] ?? ''), 'mutation'));
    }

    public function test_settings_button_reloads_only_the_column_options_without_reading_cards(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Settings)->create());

        $this->postJson('/api/final-sync/options')->assertOk()->assertJsonPath('ok', true);

        $origin = BoardColumn::query()->where(['board' => 'tarefas', 'key' => 'origem'])->sole();
        $this->assertSame([['label' => 'Cliente', 'color' => '#00c875'], ['label' => 'Interno', 'color' => '#579bfc']], $origin->options());
        Http::assertNotSent(fn (Request $request): bool => str_contains((string) ($request->data()['query'] ?? ''), 'items_page'));
        Http::assertNotSent(fn (Request $request): bool => str_contains((string) ($request->data()['query'] ?? ''), 'mutation'));
    }

    public function test_running_twice_keeps_metrics_edits_and_does_not_duplicate(): void
    {
        $task = Task::factory()->create(['board' => TaskBoard::Tasks, 'monday_item_id' => '1001']);
        $this->artisan('metrics:import-columns')->assertSuccessful();
        $origem = BoardColumn::query()->where('key', 'origem')->sole();
        $origem->update(['label' => 'Origem da demanda', 'position' => 999]);
        $this->origin = 'Interno';

        $this->artisan('metrics:import-columns')->assertSuccessful();

        $this->assertSame(count(BoardColumns::SYSTEM) + 13, BoardColumn::query()->where('board', 'tarefas')->count());
        $this->assertSame(['Origem da demanda', 999], [$origem->fresh()->label, $origem->fresh()->position]);
        $this->assertSame(12, TaskCustomValue::query()->count(), 'Revisores sem conta no Metrics ficam vazios.');
        $this->assertSame('Interno', TaskCustomValue::query()->where('board_column_id', $origem->id)->sole()->value);
        $this->assertSame(2, TaskEvent::query()->where('task_id', $task->id)->where('field', 'like', 'custom:%')->count());
    }

    public function test_dry_run_reads_monday_without_writing(): void
    {
        Task::factory()->create(['board' => TaskBoard::Tasks, 'monday_item_id' => '1001']);

        $this->artisan('metrics:import-columns', ['--dry-run' => true])->expectsOutputToContain('nada será gravado')->assertSuccessful();

        $this->assertSame([0, 0], [BoardColumn::query()->count(), TaskCustomValue::query()->count()]);
        $this->assertSame(0, TaskEvent::query()->where('field', 'like', 'custom:%')->count());
    }

    public function test_full_import_creates_the_task_with_its_custom_values(): void
    {
        $this->artisan('metrics:import-monday', ['--board' => 'tarefas', '--only' => 'columns,items'])->assertSuccessful();

        $task = Task::query()->where('monday_item_id', '1001')->sole();
        $this->assertSame('Em progresso', $task->status);
        $this->assertSame(['Revendas', 'Filiais'], TaskCustomValue::query()->where('task_id', $task->id)->whereRelation('column', 'key', 'publico_alvo')->sole()->value);
        $this->assertSame(2, TaskEvent::query()->where('field', 'like', 'custom:%')->count(), 'A etapa columns traz o histórico das colunas personalizadas.');
        $this->assertSame(0, TaskEvent::query()->where('field', 'status')->count(), 'Sem a etapa history, os campos fixos ficam sem histórico do log.');
    }

    private function monday(Request $request): mixed
    {
        $query = (string) $request['query'];
        $board = (string) ($request['variables']['board'][0] ?? '');

        return Http::response(['data' => match (true) {
            str_contains($query, 'state: all') => ['boards' => collect($request['variables']['boards'])->map(fn (string $id): array => ['id' => $id, 'state' => 'active'])->all()],
            str_contains($query, 'activity_logs') => ['boards' => [['activity_logs' => $board === self::TASKS_BOARD ? $this->logs() : []]]],
            str_contains($query, 'users(') => ['users' => [['id' => '77', 'name' => 'Ana Souza'], ['id' => '88', 'name' => 'Carlos Externo']]],
            str_contains($query, '{ columns') => ['boards' => [['columns' => $board === self::TASKS_BOARD ? $this->columns() : []]]],
            str_contains($query, 'items_page') => ['boards' => [['items_page' => ['cursor' => null, 'items' => $board === self::TASKS_BOARD ? $this->items() : []]]]],
        }]);
    }

    /**
     * @return list<array<string, string>>
     */
    private function columns(): array
    {
        $column = fn (string $id, string $title, string $type, array $settings = []): array => ['id' => $id, 'title' => $title, 'type' => $type, 'settings_str' => json_encode((object) $settings)];

        return [
            $column('name', 'Nome', 'name'),
            $column('task_status', 'Situação', 'status', ['labels' => ['0' => 'Backlog', '1' => 'Em progresso']]),
            $column('origem', 'Origem', 'status', ['labels' => ['0' => 'Cliente', '1' => 'Interno', '2' => ''], 'labels_colors' => ['0' => ['color' => '#00c875'], '1' => ['color' => '#579bfc']]]),
            $column('publico', 'Público alvo', 'dropdown', ['labels' => [['id' => 1, 'name' => 'Revendas'], ['id' => 2, 'name' => 'Filiais']]]),
            $column('solicitante', 'Solicitante', 'text'),
            $column('solucao', 'Solução proposta', 'long_text'),
            $column('esforco', 'Esforço', 'numbers'),
            $column('entrega', 'Entrega', 'date'),
            $column('task_owner', 'Resp.', 'people'),
            $column('revisores', 'Revisores', 'people'),
            $column('aprovado', 'Aprovado', 'checkbox'),
            $column('site', 'Site', 'link'),
            $column('contato', 'Contato', 'email'),
            $column('fone', 'Fone', 'phone'),
            $column('periodo', 'Período', 'timeline'),
            $column('espelho', 'Espelho', 'mirror'),
            $column('files', 'Evidências', 'file'),
            $column('subitems', 'Subelementos', 'subtasks'),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(): array
    {
        $value = fn (string $id, string $type, ?string $text, mixed $raw = null): array => ['id' => $id, 'type' => $type, 'text' => $text, 'value' => $raw === null ? null : json_encode($raw)];

        return [[
            'id' => '1001', 'name' => 'Equipamento sem posição', 'created_at' => '2025-11-01T12:00:00Z', 'updated_at' => '2026-11-05T12:00:00Z', 'creator_id' => '77',
            'column_values' => [
                $value('task_status', 'status', 'Em progresso'), $value('origem', 'status', $this->origin, ['index' => 0]),
                $value('publico', 'dropdown', 'Revendas, Filiais', ['ids' => [1, 2]]), $value('solicitante', 'text', 'Carlos'),
                $value('solucao', 'long_text', 'Mostrar no mapa', ['text' => 'Mostrar no mapa']), $value('esforco', 'numbers', '5', '5'),
                $value('entrega', 'date', '2026-12-20', ['date' => '2026-12-20']), $value('task_owner', 'people', 'Ana Souza', ['personsAndTeams' => [['id' => 77, 'kind' => 'person']]]),
                $value('revisores', 'people', 'Ana Souza, Carlos Externo', ['personsAndTeams' => [['id' => 77, 'kind' => 'person'], ['id' => 88, 'kind' => 'person']]]),
                $value('aprovado', 'checkbox', 'v', ['checked' => 'true']), $value('site', 'link', 'Site - https://yuv.com.br', ['url' => 'https://yuv.com.br', 'text' => 'Site']),
                $value('contato', 'email', 'ana@yuv.com.br', ['email' => 'ana@yuv.com.br', 'text' => 'ana@yuv.com.br']),
                $value('fone', 'phone', '+5511999990000', ['phone' => '+5511999990000', 'countryShortName' => 'BR']),
                $value('periodo', 'timeline', '2026-12-01 - 2026-12-10', ['from' => '2026-12-01', 'to' => '2026-12-10']),
                $value('espelho', 'mirror', 'Sprint 19'), $value('files', 'file', 'print.png'),
            ],
        ]];
    }

    /**
     * @return list<array<string, string>>
     */
    private function logs(): array
    {
        return [
            ['id' => 'c1', 'event' => 'update_column_value', 'user_id' => '77', 'created_at' => '17621856000000000',
                'data' => json_encode(['pulse_id' => 1001, 'column_id' => 'origem', 'previous_value' => ['label' => ['index' => 1]], 'value' => ['label' => ['text' => 'Cliente']]])],
            ['id' => 'c2', 'event' => 'update_column_value', 'user_id' => '77', 'created_at' => '17621857000000000',
                'data' => json_encode(['pulse_id' => 1001, 'column_id' => 'publico', 'previous_value' => ['chosenValues' => [['id' => 1, 'name' => 'Revendas']]], 'value' => ['chosenValues' => [['id' => 1, 'name' => 'Revendas'], ['id' => 2, 'name' => 'Filiais']]]])],
            ['id' => 'c3', 'event' => 'update_column_value', 'user_id' => '77', 'created_at' => '17621858000000000',
                'data' => json_encode(['pulse_id' => 1001, 'column_id' => 'files', 'value' => ['files' => []]])],
        ];
    }
}
