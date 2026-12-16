<?php

namespace Tests\Feature;

use App\BoardColumnType;
use App\Models\BoardColumn;
use App\Models\Task;
use App\Models\TaskCustomValue;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use App\Services\BoardColumns;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class BoardColumnApiTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->withScreens(Screen::Settings, Screen::RawData)->canUpdateItems()->create();
    }

    private function editor(): User
    {
        return User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create();
    }

    private function column(string $key, BoardColumnType $type, array $options = [], TaskBoard $board = TaskBoard::Tasks): BoardColumn
    {
        $factory = BoardColumn::factory()->state(['key' => $key, 'label' => ucfirst($key), 'board' => $board]);

        return ($options === [] ? $factory->state(['type' => $type]) : $factory->withOptions($type, $options))->create();
    }

    public function test_field_options_list_fixed_and_custom_columns_in_the_shared_format(): void
    {
        TaskFieldOption::factory()->create(['field' => 'status', 'label' => 'Em progresso', 'color' => '#fdab3d']);
        $this->column('origem', BoardColumnType::Status, ['Cliente', 'Interno']);
        BoardColumn::factory()->create(['key' => 'antiga', 'archived_at' => now()]);
        $this->actingAs($this->editor());

        $columns = collect($this->getJson('/api/task-field-options?board=tarefas')->assertOk()->json('columns'))->keyBy('key');

        $this->assertSame(['key' => 'status', 'label' => 'Status', 'type' => 'status', 'options' => [['label' => 'Em progresso', 'color' => '#fdab3d']], 'system' => true, 'hidden' => false],
            collect($columns['status'])->only(['key', 'label', 'type', 'options', 'system', 'hidden'])->all());
        $this->assertSame(['custom:origem', 'Origem', 'status', false, 'origem'], [$columns['custom:origem']['key'], $columns['custom:origem']['label'], $columns['custom:origem']['type'], $columns['custom:origem']['system'], $columns['custom:origem']['customKey']]);
        $this->assertSame(['Cliente', 'Interno'], array_column($columns['custom:origem']['options'], 'label'));
        $this->assertSame('estimate_hours', $columns['estimateHours']['field']);
        $this->assertArrayNotHasKey('custom:antiga', $columns->all());
        $this->assertSame(count(BoardColumns::SYSTEM) + 1, $columns->count());
    }

    public function test_demand_link_is_not_a_screen_column_but_stays_in_the_task_api(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        BoardColumn::factory()->create(['board' => TaskBoard::Tasks, 'key' => 'demand', 'label' => 'Conectar quadros', 'type' => BoardColumnType::Demand, 'is_system' => true]);
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $task = Task::factory()->create(['board' => TaskBoard::Tasks, 'demand_id' => $demand->id]);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view'])->create());

        $columns = collect($this->getJson('/api/task-field-options?board=tarefas')->assertOk()->json('columns'));

        $this->assertNotContains('demand', $columns->pluck('key')->all());
        $this->assertNotContains('Conectar quadros', $columns->pluck('label')->all());
        $this->getJson("/api/tasks/{$task->id}")->assertOk()->assertJsonPath('task.demandId', $demand->id);
    }

    public function test_metrics_column_read_ignores_the_board_and_lists_the_single_set_of_columns(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)
            ->withTaskPermissions(['view'])->create());

        $tasks = $this->getJson('/api/board-columns?board=tarefas')->assertOk()->assertJsonPath('canEdit', false)->json('columns');
        $this->getJson('/api/board-columns?board=funil')->assertOk()->assertJsonPath('board', 'tarefas')->assertJsonPath('columns', $tasks);
        $this->assertSame(0, BoardColumn::query()->where('board', '!=', 'tarefas')->count());
    }

    public function test_metrics_column_read_returns_403_for_a_user_who_cannot_view_tasks(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withTaskPermissions([])->create());

        $this->getJson('/api/board-columns?board=funil')->assertForbidden();
    }

    public function test_unified_board_catalog_contains_the_same_global_options_and_columns_for_every_board(): void
    {
        $this->column('origem', BoardColumnType::Text);
        TaskFieldOption::factory()->create(['board' => null, 'label' => 'Recebido', 'position' => 1]);
        TaskFieldOption::factory()->create(['board' => null, 'label' => 'Em refinamento', 'position' => 2]);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)
            ->withTaskPermissions(['view'])->create());

        $response = $this->getJson('/api/task-field-options?include_boards=1')
            ->assertOk()
            ->assertJsonPath('board', 'tarefas')
            ->assertJsonPath('boardOptions.funil.fields.status.*.label', ['Recebido', 'Em refinamento'])
            ->assertJsonPath('boardOptions.backlog.fields.status.*.label', ['Recebido', 'Em refinamento'])
            ->assertJsonPath('boardOptions.tarefas.fields.status.*.label', ['Recebido', 'Em refinamento']);

        $this->assertSame($response->json('boards.0.can'), $response->json('boards.2.can'));
        $this->assertSame('text', collect($response->json('boardOptions.funil.columns'))->firstWhere('key', 'custom:origem')['type']);
        $this->assertSame('text', collect($response->json('boardOptions.tarefas.columns'))->firstWhere('key', 'custom:origem')['type']);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withTaskPermissions([])->create())
            ->getJson('/api/task-field-options?include_boards=1&board=tarefas')->assertForbidden();
    }

    public function test_metrics_settings_can_read_columns_without_task_board_access(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        $this->actingAs(User::factory()->withScreens(Screen::Settings)->withTaskPermissions([])->create());

        $this->getJson('/api/board-columns?board=funil')->assertOk()
            ->assertJsonPath('board', 'tarefas')->assertJsonPath('canEdit', true);
        $this->getJson('/api/tasks?board=funil')->assertForbidden();
    }

    public function test_settings_admin_creates_renames_reorders_hides_and_archives_columns(): void
    {
        $this->actingAs($this->admin());

        $created = $this->postJson('/api/board-columns', ['board' => 'backlog', 'label' => 'Origem da demanda', 'type' => 'status', 'options' => [['label' => 'Cliente', 'color' => '#00c875'], ['label' => 'Interno']]])
            ->assertCreated()->assertJsonPath('column.key', 'custom:origem_da_demanda')->assertJsonPath('column.options.0.color', '#00c875');
        $id = $created->json('column.id');

        $this->patchJson("/api/board-columns/{$id}", ['label' => 'Origem', 'hidden' => true, 'options' => [['label' => 'Cliente', 'color' => '#00c875'], ['label' => 'CS', 'color' => '#579bfc']]])
            ->assertOk()->assertJsonPath('column.label', 'Origem')->assertJsonPath('column.hidden', true)->assertJsonPath('column.key', 'custom:origem_da_demanda');
        app(BoardColumns::class)->ensureSystem();
        $status = BoardColumn::query()->where('board', 'tarefas')->where('key', 'status')->value('id');
        $this->postJson('/api/board-columns/reorder', ['board' => 'backlog', 'ids' => [$id, $status]])->assertOk();
        $this->postJson("/api/board-columns/{$id}/archive", ['archived' => true])->assertOk()->assertJsonPath('column.archivedAt', fn (?string $at): bool => $at !== null);

        $column = BoardColumn::query()->findOrFail($id);
        $this->assertSame(['Origem', ['Cliente', 'CS'], 10], [$column->label, array_column($column->options(), 'label'), $column->position]);
        $this->assertSame(20, BoardColumn::query()->findOrFail($status)->position);
        $this->assertNotContains('custom:origem_da_demanda', array_column(app(BoardColumns::class)->screenColumns(TaskBoard::Backlog), 'key'));
        $this->getJson('/api/board-columns?board=backlog')->assertOk()->assertJsonPath('canEdit', true)
            ->assertJsonFragment(['key' => 'custom:origem_da_demanda', 'label' => 'Origem']);
    }

    public function test_column_management_requires_settings_or_editing_the_board_from_the_boards_screen(): void
    {
        $column = $this->column('origem', BoardColumnType::Status, ['Cliente']);
        $this->actingAs(User::factory()->withScreens(Screen::Dashboard)->canUpdateItems()->create());
        $this->getJson('/api/board-columns')->assertForbidden();
        $this->postJson('/api/board-columns', ['board' => 'tarefas', 'label' => 'X', 'type' => 'text'])->assertForbidden();

        $viewer = User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view'])->create();
        $this->actingAs($viewer)->getJson('/api/task-field-options?board=tarefas')->assertOk()->assertJsonPath('canManageColumns', false);
        $this->postJson('/api/board-columns', ['board' => 'tarefas', 'label' => 'X', 'type' => 'text'])->assertForbidden();
        $this->patchJson("/api/board-columns/{$column->id}", ['label' => 'Y'])->assertForbidden();
        $this->postJson("/api/board-columns/{$column->id}/archive", ['archived' => true])->assertForbidden();
        $this->postJson("/api/board-columns/{$column->id}/duplicate")->assertForbidden();
        $this->postJson("/api/board-columns/{$column->id}/labels", ['options' => [['label' => 'CS']]])->assertForbidden();
        $this->assertSame(['Origem', null, ['Cliente']], [$column->fresh()->label, $column->fresh()->archived_at, array_column($column->fresh()->options(), 'label')]);

        $boardEditor = User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view', 'edit'])->create();
        $this->actingAs($boardEditor)->getJson('/api/task-field-options?board=tarefas')->assertJsonPath('canManageColumns', true);
        $this->postJson('/api/board-columns', ['board' => 'tarefas', 'label' => 'Prazo', 'type' => 'date'])->assertCreated();
        $this->postJson('/api/board-columns', ['board' => 'backlog', 'label' => 'Entrega', 'type' => 'date'])->assertCreated()->assertJsonPath('column.board', 'tarefas');
        $this->actingAs(User::factory()->withScreens(Screen::Settings)->create())
            ->patchJson("/api/board-columns/{$column->id}", ['label' => 'Origem da demanda'])->assertOk();
    }

    public function test_cell_label_editor_changes_the_global_options_and_renames_saved_values_on_every_board(): void
    {
        $this->actingAs($this->admin());
        foreach (['A fazer' => '#c4c4c4', 'Fazendo' => '#fdab3d', 'Feito' => '#00c875'] as $label => $color) {
            TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => $label, 'color' => $color, 'position' => 0]);
        }
        app(BoardColumns::class)->ensureSystem(TaskBoard::Tasks);
        $status = BoardColumn::query()->where('board', 'tarefas')->where('key', 'status')->firstOrFail();
        $doing = Task::factory()->create(['board' => TaskBoard::Tasks, 'status' => 'Fazendo']);
        $done = Task::factory()->create(['board' => TaskBoard::Tasks, 'status' => 'Feito']);
        $otherBoard = Task::factory()->create(['board' => TaskBoard::Backlog, 'status' => 'Fazendo']);
        $events = $doing->events()->count();

        $this->postJson("/api/board-columns/{$status->id}/labels", ['options' => [
            ['label' => 'Feito', 'color' => '#037f4c', 'from' => 'Feito'],
            ['label' => 'Em andamento', 'color' => '#fdab3d', 'from' => 'Fazendo'],
            ['label' => 'Bloqueado', 'color' => '#e2445c'],
        ]])->assertOk()->assertJsonPath('options', [
            ['label' => 'Feito', 'color' => '#037f4c'], ['label' => 'Em andamento', 'color' => '#fdab3d'], ['label' => 'Bloqueado', 'color' => '#e2445c'],
        ]);

        $this->assertSame(['Em andamento', 'Feito', 'Em andamento'], [$doing->fresh()->status, $done->fresh()->status, $otherBoard->fresh()->status]);
        $this->assertSame($events, $doing->events()->count());
        $this->assertSame(['Feito', 'Em andamento', 'Bloqueado'], array_column(TaskFieldOption::labels('status', TaskBoard::Backlog), 'label'));
        $this->assertSame(0, TaskFieldOption::query()->whereNotNull('board')->where('field', 'status')->count(), 'Não cria opções por quadro.');

        // Trocar dois nomes entre si e retirar uma etiqueta (arquivada) na mesma gravação.
        $this->postJson("/api/board-columns/{$status->id}/labels", ['options' => [
            ['label' => 'Em andamento', 'color' => '#037f4c', 'from' => 'Feito'],
            ['label' => 'Feito', 'color' => '#fdab3d', 'from' => 'Em andamento'],
        ]])->assertOk();

        $this->assertSame(['Feito', 'Em andamento'], [$doing->fresh()->status, $done->fresh()->status]);
        $this->assertSame(['Em andamento', 'Feito'], array_column(TaskFieldOption::labels('status', TaskBoard::Tasks), 'label'));
        $this->assertNotNull(TaskFieldOption::query()->whereNull('board')->where('label', 'Bloqueado')->value('archived_at'));
        $this->postJson("/api/board-columns/{$status->id}/labels", ['options' => []])->assertUnprocessable()->assertJsonValidationErrors('options');
        $estimate = BoardColumn::query()->where('board', 'tarefas')->where('key', 'estimateHours')->firstOrFail();
        $this->postJson("/api/board-columns/{$estimate->id}/labels", ['options' => [['label' => 'X']]])->assertUnprocessable()->assertJsonValidationErrors('options');
    }

    public function test_cell_label_editor_renames_custom_status_and_tag_values(): void
    {
        $this->actingAs($this->admin());
        $origin = $this->column('origem', BoardColumnType::Status, ['Cliente', 'Interno']);
        $tags = $this->column('areas', BoardColumnType::Tags, ['Front', 'Back']);
        $task = Task::factory()->create();
        app(BoardColumns::class)->apply($task, ['origem' => 'Cliente', 'areas' => ['Front', 'Back']], record: false);

        $this->postJson("/api/board-columns/{$origin->id}/labels", ['options' => [['label' => 'Cliente externo', 'color' => '#579bfc', 'from' => 'Cliente'], ['label' => 'CS']]])
            ->assertOk()->assertJsonPath('options.0', ['label' => 'Cliente externo', 'color' => '#579bfc']);
        $this->postJson("/api/board-columns/{$tags->id}/labels", ['options' => [['label' => 'Backend', 'from' => 'Back'], ['label' => 'Front', 'from' => 'Front']]])->assertOk();

        $values = TaskCustomValue::query()->where('task_id', $task->id)->get()->keyBy('board_column_id');
        $this->assertSame(['Cliente externo', 'Cliente externo'], [$values[$origin->id]->value, $values[$origin->id]->value_text]);
        $this->assertSame([['Front', 'Backend'], '|Front|Backend|'], [$values[$tags->id]->value, $values[$tags->id]->value_text]);
        $this->assertSame(['Cliente externo', 'CS'], array_column($origin->fresh()->options(), 'label'));
    }

    public function test_duplicate_copies_the_structure_and_optionally_the_values(): void
    {
        $this->actingAs($this->admin());
        $origin = $this->column('origem', BoardColumnType::Status, ['Cliente', 'Interno']);
        $task = Task::factory()->create(['estimate_hours' => 5]);
        app(BoardColumns::class)->apply($task, ['origem' => 'Interno'], record: false);

        $empty = $this->postJson("/api/board-columns/{$origin->id}/duplicate")->assertCreated()
            ->assertJsonPath('column.label', 'Origem (cópia)')->assertJsonPath('column.options.1.label', 'Interno')->json('column.id');
        $filled = $this->postJson("/api/board-columns/{$origin->id}/duplicate", ['withValues' => true])->assertCreated()->json('column.id');
        $estimate = BoardColumn::query()->where('board', 'tarefas')->where('key', 'estimateHours')->firstOrFail();
        $hours = $this->postJson("/api/board-columns/{$estimate->id}/duplicate", ['withValues' => true])->assertCreated()->assertJsonPath('column.system', false)->json('column.id');
        $sprint = BoardColumn::query()->where('board', 'tarefas')->where('key', 'sprints')->firstOrFail();
        $this->postJson("/api/board-columns/{$sprint->id}/duplicate")->assertUnprocessable()->assertJsonValidationErrors('column');

        $values = TaskCustomValue::query()->where('task_id', $task->id)->pluck('value', 'board_column_id');
        $this->assertArrayNotHasKey($empty, $values->all());
        $this->assertSame('Interno', $values[$filled]);
        $this->assertEquals(5, $values[$hours]);
    }

    public function test_fixed_columns_only_change_label_order_and_visibility(): void
    {
        $this->actingAs($this->admin());
        app(BoardColumns::class)->ensureSystem(TaskBoard::Tasks);
        $status = BoardColumn::query()->where('board', 'tarefas')->where('key', 'status')->firstOrFail();

        $this->patchJson("/api/board-columns/{$status->id}", ['label' => 'Situação', 'hidden' => true])->assertOk()->assertJsonPath('column.label', 'Situação');
        $this->patchJson("/api/board-columns/{$status->id}", ['type' => 'text'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->postJson("/api/board-columns/{$status->id}/archive", ['archived' => true])->assertUnprocessable()->assertJsonValidationErrors('archived');

        $this->assertSame(['Situação', true, BoardColumnType::Status, null], [$status->fresh()->label, $status->fresh()->hidden, $status->fresh()->type, $status->fresh()->archived_at]);
    }

    public function test_type_change_converts_filled_values_only_when_safe(): void
    {
        $this->actingAs($this->admin());
        $number = $this->column('pontos', BoardColumnType::Number);
        $status = $this->column('fase', BoardColumnType::Status, ['Nova', 'Feita']);
        $empty = $this->column('vazia', BoardColumnType::Number);
        $task = Task::factory()->create();
        app(BoardColumns::class)->apply($task, ['pontos' => 8, 'fase' => 'Nova'], record: false);

        $this->patchJson("/api/board-columns/{$number->id}", ['type' => 'date'])->assertUnprocessable()->assertJsonValidationErrors(['type' => 'com 1 task(s) preenchida(s)']);
        $this->patchJson("/api/board-columns/{$number->id}", ['type' => 'text'])->assertOk();
        $this->patchJson("/api/board-columns/{$status->id}", ['type' => 'tags'])->assertOk()->assertJsonPath('column.options.1.label', 'Feita');
        $this->patchJson("/api/board-columns/{$empty->id}", ['type' => 'people'])->assertOk();

        $values = TaskCustomValue::query()->where('task_id', $task->id)->get()->keyBy('board_column_id');
        $this->assertSame(['8', '8'], [$values[$number->id]->value, $values[$number->id]->value_text]);
        $this->assertSame([['Nova'], '|Nova|'], [$values[$status->id]->value, $values[$status->id]->value_text]);
    }

    public function test_task_values_are_validated_by_type_and_recorded_in_the_history(): void
    {
        $editor = $this->editor();
        $ana = User::factory()->create(['name' => 'Ana']);
        $this->column('origem', BoardColumnType::Status, ['Cliente', 'Interno']);
        $this->column('publico', BoardColumnType::Tags, ['Revendas', 'Clientes', 'Filiais']);
        $this->column('pontos', BoardColumnType::Number);
        $this->column('entrega', BoardColumnType::Date);
        $this->column('revisores', BoardColumnType::People);
        $this->column('aprovado', BoardColumnType::Checkbox);
        $this->column('site', BoardColumnType::Link);
        $this->column('contato', BoardColumnType::Email);
        $this->column('fone', BoardColumnType::Phone);
        $this->column('periodo', BoardColumnType::Timeline);
        $this->column('notas', BoardColumnType::LongText);
        $this->column('outro_quadro', BoardColumnType::Text, board: TaskBoard::Backlog);
        $task = Task::factory()->create(['board' => TaskBoard::Tasks]);
        $this->actingAs($editor);

        $this->patchJson("/api/tasks/{$task->id}", ['custom' => [
            'origem' => 'Parceiro', 'publico' => ['Revendas', 'Outros'], 'pontos' => 'muitos', 'entrega' => '2026-02-30', 'revisores' => [999],
            'aprovado' => 'talvez', 'site' => 'yuv.com.br', 'contato' => 'ana@', 'fone' => 'abc', 'periodo' => ['from' => '2026-12-10', 'to' => '2026-12-01'],
            'outro_quadro' => 'x',
        ]])->assertUnprocessable()->assertJsonValidationErrors([
            'custom.origem' => 'a opção "Parceiro" não existe', 'custom.publico' => 'a etiqueta "Outros" não existe', 'custom.pontos' => 'informe um número',
            'custom.entrega' => 'AAAA-MM-DD', 'custom.revisores' => 'pessoa não encontrada', 'custom.aprovado' => 'sim ou não', 'custom.site' => 'http',
            'custom.contato' => 'e-mail válido', 'custom.fone' => 'telefone', 'custom.periodo' => 'antes do início', 'custom.outro_quadro' => 'A coluna "outro_quadro" não existe.',
        ]);
        $this->assertSame(0, TaskCustomValue::query()->count());

        $response = $this->patchJson("/api/tasks/{$task->id}", ['custom' => [
            'origem' => 'Cliente', 'custom:publico' => ['Filiais', 'Revendas'], 'pontos' => '13.5', 'entrega' => '2026-12-20', 'revisores' => [$ana->id],
            'aprovado' => true, 'site' => 'https://yuv.com.br', 'contato' => 'Ana@Yuv.com.br', 'fone' => '+55 (11) 99999-0000',
            'periodo' => ['from' => '2026-12-01', 'to' => '2026-12-10'], 'notas' => "Linha 1\nLinha 2",
        ]])->assertOk();

        $response->assertJsonPath('task.custom.origem', 'Cliente')->assertJsonPath('task.custom.publico', ['Revendas', 'Filiais'])
            ->assertJsonPath('task.custom.pontos', 13.5)->assertJsonPath('task.custom.revisores', [$ana->id])->assertJsonPath('task.custom.aprovado', true)
            ->assertJsonPath('task.custom.contato', 'ana@yuv.com.br')->assertJsonPath('task.custom.periodo', ['from' => '2026-12-01', 'to' => '2026-12-10']);
        $history = collect($response->json('task.history'))->keyBy('field');
        $this->assertSame(['Origem', null, 'Cliente'], [$history['custom:origem']['label'], $history['custom:origem']['from'], $history['custom:origem']['to']]);
        $this->assertSame($editor->id, $task->events()->where('field', 'custom:origem')->value('user_id'));

        $this->patchJson("/api/tasks/{$task->id}", ['custom' => ['origem' => 'Interno', 'aprovado' => false, 'pontos' => null]])->assertOk()
            ->assertJsonMissingPath('task.custom.pontos')->assertJsonMissingPath('task.custom.aprovado');
        $last = fn (string $field): array => [$task->events()->where('field', $field)->reorder()->latest('id')->first()->from_value, $task->events()->where('field', $field)->reorder()->latest('id')->first()->to_value];
        $this->assertSame([['Cliente', 'Interno'], [true, false]], [$last('custom:origem'), $last('custom:aprovado')]);
        $this->patchJson("/api/tasks/{$task->id}", ['custom' => ['origem' => 'Interno']])->assertOk();
        $this->assertSame(2, $task->events()->where('field', 'custom:origem')->count(), 'Sem mudança, sem histórico.');
    }

    public function test_list_and_detail_return_custom_values_of_the_task_board_only(): void
    {
        $this->column('origem', BoardColumnType::Text);
        $archived = $this->column('antiga', BoardColumnType::Text);
        $task = Task::factory()->create(['board' => TaskBoard::Tasks]);
        app(BoardColumns::class)->apply($task, ['origem' => 'Cliente', 'antiga' => 'guardado'], record: false);
        $archived->update(['archived_at' => now()]);
        $empty = Task::factory()->create(['board' => TaskBoard::Tasks]);
        $this->actingAs($this->editor());

        $listed = collect($this->getJson('/api/tasks?board=tarefas')->assertOk()->json('tasks'))->keyBy('id');
        $this->assertSame(['origem' => 'Cliente'], $listed[$task->id]['custom']);
        $this->assertStringContainsString('"custom":{}', $this->getJson("/api/tasks/{$empty->id}")->assertOk()->getContent());
        $this->getJson("/api/tasks/{$task->id}")->assertJsonPath('task.custom', ['origem' => 'Cliente']);
        $this->assertSame('guardado', TaskCustomValue::query()->where('board_column_id', $archived->id)->value('value_text'), 'Arquivar guarda os valores.');
    }

    public function test_a_funnel_task_saves_and_reads_a_column_that_only_existed_in_tarefas(): void
    {
        $this->column('ambiente', BoardColumnType::Status, ['Homologação', 'Produção']);
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $this->actingAs($this->editor());

        $modalColumns = collect($this->getJson('/api/task-field-options?board=funil')->assertOk()->json('columns'))->keyBy('key');
        $this->assertSame('ambiente', $modalColumns['custom:ambiente']['customKey']);
        $this->patchJson("/api/tasks/{$demand->id}", ['custom' => ['ambiente' => 'Produção']])->assertOk()->assertJsonPath('task.custom.ambiente', 'Produção');

        $this->getJson("/api/tasks/{$demand->id}")->assertJsonPath('task.custom', ['ambiente' => 'Produção']);
        $this->assertDatabaseHas('task_events', ['task_id' => $demand->id, 'field' => 'custom:ambiente']);
    }

    public function test_where_custom_filters_tasks_by_custom_column_values(): void
    {
        $this->column('publico', BoardColumnType::Tags, ['Revendas', 'Clientes']);
        $this->column('pontos', BoardColumnType::Number);
        $this->column('cliente_final', BoardColumnType::Text);
        $columns = app(BoardColumns::class);
        $a = Task::factory()->create(['board' => TaskBoard::Tasks]);
        $b = Task::factory()->create(['board' => TaskBoard::Tasks]);
        $c = Task::factory()->create(['board' => TaskBoard::Backlog]);
        $columns->apply($a, ['publico' => ['Revendas', 'Clientes'], 'pontos' => 3, 'cliente_final' => 'SAT 24 horas'], record: false);
        $columns->apply($b, ['publico' => ['Clientes'], 'pontos' => 13], record: false);
        $columns->apply($c, ['publico' => ['Revendas']], record: false);
        $ids = fn (string $key, string $operator, mixed $value = null): array => Task::query()->whereCustom($key, $operator, $value)->orderBy('id')->pluck('id')->all();

        $this->assertSame([$a->id, $c->id], $ids('custom:publico', 'eq', 'Revendas'));
        $this->assertSame([$b->id], $ids('publico', 'neq', 'Revendas'));
        $this->assertSame([$a->id, $b->id], $ids('publico', 'in', ['Clientes']));
        $this->assertSame([$b->id], $ids('pontos', 'gt', 5));
        $this->assertSame([$a->id], $ids('pontos', 'lte', 3));
        $this->assertSame([$a->id], $ids('cliente_final', 'contains', '24'));
        $this->assertSame([$b->id, $c->id], $ids('cliente_final', 'empty'));
        $this->assertSame([], $ids('inexistente', 'eq', 'x'));
        $this->actingAs($this->editor());
        $filter = fn (array $rule): array => collect($this->getJson('/api/tasks?board=tarefas&filter='.urlencode(json_encode(['conjunction' => 'and', 'rules' => [$rule]])))
            ->assertOk()->json('tasks'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$a->id], $filter(['column' => 'custom:publico', 'operator' => 'is', 'value' => ['Revendas']]));
        $this->assertSame([$b->id], $filter(['column' => 'custom:publico', 'operator' => 'is_not', 'value' => ['Revendas']]));
        $this->assertSame([$b->id], $filter(['column' => 'custom:pontos', 'operator' => 'gt', 'value' => 5]));
        $unifiedFilter = fn (array $rule): array => collect($this->getJson('/api/tasks?filter='.urlencode(json_encode(['rules' => [$rule]])))
            ->assertOk()->json('tasks'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$a->id, $c->id], $unifiedFilter(['column' => 'custom:backlog:publico', 'operator' => 'is', 'value' => ['Revendas']]), 'O quadro das visões antigas é ignorado: a coluna é global.');
        $this->assertSame([$b->id], $unifiedFilter(['column' => 'custom:tarefas:publico', 'operator' => 'is_not', 'value' => ['Revendas']]));
        $this->expectException(InvalidArgumentException::class);
        $ids('pontos', 'between', 1);
    }
}
