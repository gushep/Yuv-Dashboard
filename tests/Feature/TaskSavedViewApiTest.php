<?php

namespace Tests\Feature;

use App\BoardColumnType;
use App\Models\BoardColumn;
use App\Models\Task;
use App\Models\TaskCustomValue;
use App\Models\TaskSavedView;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskSavedViewApiTest extends TestCase
{
    use RefreshDatabase;

    /** Sem as visualizações do sistema (antigas abas da tela Tarefas), para cada teste montar só as suas. */
    protected function setUp(): void
    {
        parent::setUp();
        TaskSavedView::query()->whereNull('user_id')->delete();
    }

    public function test_system_views_replace_the_old_tasks_screen_tabs_without_duplicating(): void
    {
        $migration = require database_path('migrations/2026_12_04_100100_seed_tasks_screen_shared_views.php');
        $migration->up();
        $migration->up();

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => ['view']])->create())
            ->getJson('/api/task-saved-views?board=tarefas')->assertOk()
            ->assertJsonPath('views.*.name', ['Visão 360°', 'Sprint atual', 'Suporte', 'Épicos'])
            ->assertJsonPath('views.1.shared', true)
            ->assertJsonPath('views.1.owner', null)
            ->assertJsonPath('views.1.config.filter.rules.0', ['column' => 'sprints', 'operator' => 'is', 'value' => ['current']])
            ->assertJsonPath('views.2.config.filter.rules.0.value', ['Suporte']);
        $this->assertSame(['Roadmap'], TaskSavedView::query()->where('board', 'funil')->pluck('name')->all());
        $this->assertSame(['Backlog'], TaskSavedView::query()->where('board', 'backlog')->pluck('name')->all());
    }

    public function test_listing_shows_only_the_views_of_the_user_on_the_chosen_board(): void
    {
        $user = User::factory()->create();
        $mine = TaskSavedView::factory()->for($user)->create(['name' => 'Minhas altas']);
        TaskSavedView::factory()->for($user)->create(['board' => TaskBoard::Funnel]);
        TaskSavedView::factory()->create(['name' => 'Visão de outra pessoa']);

        $this->actingAs($user)->getJson('/api/task-saved-views?board=tarefas')
            ->assertOk()
            ->assertJsonCount(1, 'views')
            ->assertJsonPath('views.0.id', $mine->id)
            ->assertJsonPath('views.0.filters.priority', 'Alta')
            ->assertDontSee('Visão de outra pessoa');
    }

    public function test_user_saves_a_view_with_filters_mode_and_sorting(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/api/task-saved-views', [
            'name' => 'Bugs da sprint',
            'board' => 'tarefas',
            'mode' => 'list',
            'filters' => ['type' => 'Bug', 'sprint' => 7, 'archived' => false, 'sort' => 'priority', 'direction' => 'desc'],
        ])->assertCreated()
            ->assertJsonPath('view.name', 'Bugs da sprint')
            ->assertJsonPath('view.mode', 'list')
            ->assertJsonPath('view.filters.sprint', 7)
            ->assertJsonPath('view.filters.direction', 'desc');

        $this->assertDatabaseHas('task_saved_views', ['user_id' => $user->id, 'name' => 'Bugs da sprint', 'board' => 'tarefas', 'mode' => 'list']);
    }

    public function test_view_without_mode_opens_as_kanban(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/api/task-saved-views', ['name' => 'Padrão', 'board' => 'backlog', 'filters' => []])
            ->assertCreated()->assertJsonPath('view.mode', 'board');
    }

    public function test_name_is_unique_per_user_and_board_and_unknown_filters_are_rejected(): void
    {
        $user = User::factory()->create();
        TaskSavedView::factory()->for($user)->create(['name' => 'Altas']);
        TaskSavedView::factory()->create(['name' => 'Da outra pessoa']);
        $this->actingAs($user);

        $this->postJson('/api/task-saved-views', ['name' => 'Altas', 'board' => 'tarefas', 'filters' => []])
            ->assertUnprocessable()->assertJsonValidationErrors(['name' => 'Já existe uma visão com esse nome neste quadro.']);
        $this->postJson('/api/task-saved-views', ['name' => 'Altas', 'board' => 'funil', 'filters' => []])->assertCreated();
        $this->postJson('/api/task-saved-views', ['name' => 'Da outra pessoa', 'board' => 'tarefas', 'filters' => []])->assertCreated();
        $this->postJson('/api/task-saved-views', ['name' => 'Estranha', 'board' => 'tarefas', 'filters' => ['status' => 'x']])
            ->assertUnprocessable()->assertJsonValidationErrors(['filters' => 'Filtro desconhecido na visão.']);
        $this->postJson('/api/task-saved-views', ['name' => 'Modo', 'board' => 'tarefas', 'mode' => 'galeria', 'filters' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('mode');
    }

    public function test_owner_updates_and_deletes_the_view(): void
    {
        $user = User::factory()->create();
        $view = TaskSavedView::factory()->for($user)->create();
        $this->actingAs($user);

        $this->patchJson("/api/task-saved-views/{$view->id}", ['filters' => ['assignee' => $user->id], 'mode' => 'list'])
            ->assertOk()->assertJsonPath('view.filters.assignee', $user->id)->assertJsonPath('view.mode', 'list');
        $this->deleteJson("/api/task-saved-views/{$view->id}")->assertOk();

        $this->assertModelMissing($view);
    }

    public function test_someone_else_cannot_update_or_delete_the_view(): void
    {
        $view = TaskSavedView::factory()->create(['filters' => ['priority' => 'Alta']]);
        $this->actingAs(User::factory()->create());

        $this->patchJson("/api/task-saved-views/{$view->id}", ['filters' => []])->assertForbidden();
        $this->deleteJson("/api/task-saved-views/{$view->id}")->assertForbidden();

        $this->assertSame(['priority' => 'Alta'], $view->fresh()->filters);
    }

    public function test_view_cannot_be_saved_for_a_board_the_user_does_not_see(): void
    {
        $user = User::factory()->withBoardPermissions(['tarefas' => ['view']])->create();

        $this->actingAs($user)->postJson('/api/task-saved-views', ['name' => 'Funil', 'board' => 'funil', 'filters' => []])->assertForbidden();
        $this->assertDatabaseCount('task_saved_views', 0);
    }

    public function test_shared_views_appear_for_everyone_who_sees_the_board_in_tab_order(): void
    {
        $viewer = User::factory()->withBoardPermissions(['tarefas' => ['view']])->create();
        $second = TaskSavedView::factory()->shared(2)->create(['name' => 'QA']);
        $first = TaskSavedView::factory()->shared(1)->create(['name' => 'Sprint ativo']);
        TaskSavedView::factory()->shared()->create(['board' => TaskBoard::Funnel, 'name' => 'Funil novo']);
        $mine = TaskSavedView::factory()->for($viewer)->create(['name' => 'Minha']);

        $this->actingAs($viewer)->getJson('/api/task-saved-views?board=tarefas')
            ->assertOk()
            ->assertJsonPath('views.*.id', [$first->id, $second->id, $mine->id])
            ->assertJsonPath('views.0.shared', true)
            ->assertJsonPath('views.0.can.edit', false)
            ->assertJsonPath('views.2.can.edit', true);
        $this->getJson('/api/task-saved-views')->assertOk()->assertDontSee('Funil novo');
    }

    public function test_board_editor_creates_a_shared_view_with_the_board_configuration(): void
    {
        $editor = User::factory()->canUpdateItems()->create();
        TaskSavedView::factory()->shared(4)->create();
        $config = [
            'filter' => ['conjunction' => 'or', 'rules' => [['column' => 'status', 'operator' => 'is', 'value' => ['Fazendo']]]],
            'people' => [$editor->id], 'hiddenColumns' => ['client', 'module'], 'groupBy' => 'sprints',
            'sort' => ['key' => 'priority', 'direction' => 'desc'], 'showEmptyGroups' => true,
            'columnOrder' => ['name', 'custom:origem', 'status'], 'collapsedColumns' => ['client'],
        ];

        $this->actingAs($editor)->postJson('/api/task-saved-views', ['name' => 'Sprint ativo', 'board' => 'tarefas', 'shared' => true, 'mode' => 'list', 'config' => $config])
            ->assertCreated()
            ->assertJsonPath('view.shared', true)
            ->assertJsonPath('view.position', 5)
            ->assertJsonPath('view.config.groupBy', 'sprints')
            ->assertJsonPath('view.config.filter.rules.0.value', ['Fazendo'])
            ->assertJsonPath('view.config.columnOrder', ['name', 'custom:origem', 'status'])
            ->assertJsonPath('view.config.collapsedColumns', ['client'])
            ->assertJsonPath('view.owner.id', $editor->id);
    }

    public function test_only_board_editors_create_change_reorder_and_delete_shared_views(): void
    {
        $viewer = User::factory()->withBoardPermissions(['tarefas' => ['view', 'comment']])->create();
        $view = TaskSavedView::factory()->shared()->create(['name' => 'Backlog']);
        $own = TaskSavedView::factory()->for($viewer)->create();
        $this->actingAs($viewer);

        $this->postJson('/api/task-saved-views', ['name' => 'QA', 'board' => 'tarefas', 'shared' => true])->assertForbidden();
        $this->patchJson("/api/task-saved-views/{$view->id}", ['name' => 'Outro'])->assertForbidden();
        $this->deleteJson("/api/task-saved-views/{$view->id}")->assertForbidden();
        $this->postJson('/api/task-saved-views/reorder', ['board' => 'tarefas', 'ids' => [$view->id]])->assertForbidden();
        $this->patchJson("/api/task-saved-views/{$own->id}", ['shared' => true])->assertForbidden();
        $this->assertSame('Backlog', $view->fresh()->name);
        $this->assertFalse($own->fresh()->shared);
    }

    public function test_another_board_editor_updates_and_reorders_shared_views(): void
    {
        $first = TaskSavedView::factory()->shared(0)->create();
        $second = TaskSavedView::factory()->shared(1)->create();
        $this->actingAs(User::factory()->canUpdateItems()->create());

        $this->patchJson("/api/task-saved-views/{$first->id}", ['config' => ['groupBy' => 'status', 'hiddenColumns' => ['client']]])
            ->assertOk()->assertJsonPath('view.config.groupBy', 'status');
        $this->postJson('/api/task-saved-views/reorder', ['board' => 'tarefas', 'ids' => [$second->id, $first->id]])->assertOk();

        $this->assertSame([1, 0], [$first->fresh()->position, $second->fresh()->position]);
        $this->patchJson("/api/task-saved-views/{$first->id}", ['shared' => false])->assertUnprocessable()->assertJsonValidationErrors('shared');
    }

    public function test_shared_view_names_are_unique_on_the_board_and_invalid_filters_are_rejected(): void
    {
        TaskSavedView::factory()->shared()->create(['name' => 'Suporte']);
        $this->actingAs(User::factory()->canUpdateItems()->create());

        $this->postJson('/api/task-saved-views', ['name' => 'Suporte', 'board' => 'tarefas', 'shared' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/task-saved-views', ['name' => 'Ruim', 'board' => 'tarefas', 'config' => ['filter' => ['rules' => [['column' => 'senha', 'operator' => 'is', 'value' => 'x']]]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['config.filter' => 'Coluna desconhecida no filtro: senha.']);
        $this->postJson('/api/task-saved-views', ['name' => 'Ruim', 'board' => 'tarefas', 'config' => ['cor' => 'azul']])
            ->assertUnprocessable()->assertJsonValidationErrors('config');
    }

    public function test_visao_360_lists_every_visible_board_grouped_by_board_with_permissions_per_task(): void
    {
        $seed = require database_path('migrations/2026_12_04_100100_seed_tasks_screen_shared_views.php');
        $seed->up();
        $allBoards = require database_path('migrations/2026_12_04_100200_show_all_boards_on_visao_360_view.php');
        $allBoards->up();
        $allBoards->up();
        $user = User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => ['view', 'edit'], 'funil' => ['view']])->create();
        $task = Task::factory()->create(['board' => TaskBoard::Tasks]);
        $demand = Task::factory()->create(['board' => TaskBoard::Funnel]);
        Task::factory()->create(['board' => TaskBoard::Backlog]);
        $this->actingAs($user);

        $this->getJson('/api/task-saved-views?board=tarefas')->assertOk()
            ->assertJsonPath('views.0.name', 'Visão 360°')
            ->assertJsonPath('views.0.config', ['allBoards' => true, 'groupBy' => 'board']);
        $listing = $this->getJson('/api/tasks?group_by=board&per_page=200')->assertOk();

        $this->assertEqualsCanonicalizing([$task->id, $demand->id], $listing->json('tasks.*.id'));
        $this->assertEqualsCanonicalizing([['key' => 'tarefas', 'count' => 1], ['key' => 'funil', 'count' => 1]],
            collect($listing->json('groups'))->map(fn (array $group): array => ['key' => $group['key'], 'count' => $group['count']])->all());
        $can = collect($listing->json('tasks'))->mapWithKeys(fn (array $each): array => [$each['board'] => $each['can']['edit']])->all();
        $this->assertTrue($can['tarefas']);
        $this->assertFalse($can['funil']);
    }

    public function test_quick_filters_become_shared_views_using_fixed_fields_or_custom_columns(): void
    {
        $rework = BoardColumn::factory()->create(['key' => 'retrabalho_monday', 'label' => 'Retrabalho', 'type' => BoardColumnType::Checkbox]);
        $migration = require database_path('migrations/2026_12_04_100300_seed_tasks_quick_filter_views.php');
        $migration->up();
        $migration->up();
        $bug = Task::factory()->create(['production_bug' => true]);
        Task::factory()->create(['production_bug' => false, 'rework' => true]);
        $redone = Task::factory()->create();
        TaskCustomValue::factory()->for($redone)->create(['board_column_id' => $rework->id, 'value' => true, 'value_text' => '1']);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => ['view']])->create());

        $views = collect($this->getJson('/api/task-saved-views?board=tarefas')->assertOk()->json('views'))->keyBy('name');

        $this->assertSame(['Bug prod.', 'Melhorias', 'Retrabalho'], $views->keys()->all());
        $this->assertTrue($views->every(fn (array $view): bool => $view['shared'] && $view['owner'] === null && $view['mode'] === 'list'));
        $this->assertSame('newFeature', $views['Melhorias']['config']['filter']['rules'][0]['column']);
        $ids = fn (string $name): array => $this->getJson('/api/tasks?'.http_build_query(['board' => 'tarefas', 'filter' => json_encode($views[$name]['config']['filter'])]))
            ->assertOk()->json('tasks.*.id');
        $this->assertSame([$bug->id], $ids('Bug prod.'));
        $this->assertSame([$redone->id], $ids('Retrabalho'));
    }

    public function test_view_keeps_the_all_boards_option(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/api/task-saved-views', ['name' => 'Tudo', 'board' => 'tarefas', 'mode' => 'list', 'config' => ['allBoards' => true, 'groupBy' => 'board']])
            ->assertCreated()->assertJsonPath('view.config.allBoards', true);
    }

    public function test_views_require_the_tasks_screen(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Dashboard)->create())
            ->getJson('/api/task-saved-views')->assertForbidden();
    }
}
