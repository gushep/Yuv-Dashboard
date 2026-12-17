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

    /** Recria as visões do sistema como eram antes da lista única (uma por quadro) e roda a conversão para globais. */
    private function seedOldBoardViewsAndConvert(): void
    {
        foreach (['2026_12_04_100100_seed_tasks_screen_shared_views', '2026_12_04_100200_show_all_boards_on_visao_360_view', '2026_12_04_100300_seed_tasks_quick_filter_views'] as $seed) {
            (require database_path("migrations/{$seed}.php"))->up();
        }
        $conversion = require database_path('migrations/2026_12_15_134650_convert_task_saved_views_to_global.php');
        $conversion->up();
        $conversion->up();
    }

    public function test_old_board_views_become_global_with_a_board_filter_in_one_team_order(): void
    {
        $owner = User::factory()->create();
        $legacy = TaskSavedView::factory()->for($owner)->onBoard(TaskBoard::Funnel)->create(['name' => 'Bugs', 'filters' => ['type' => 'Bug'], 'mode' => 'list']);
        $either = TaskSavedView::factory()->for($owner)->onBoard(TaskBoard::Backlog)->create(['name' => 'Altas ou críticas', 'config' => [
            'filter' => ['conjunction' => 'or', 'rules' => [['column' => 'priority', 'operator' => 'is', 'value' => ['Alta']], ['column' => 'priority', 'operator' => 'is', 'value' => ['Crítica']]]],
        ]]);
        TaskSavedView::factory()->for($owner)->onBoard(TaskBoard::Tasks)->create(['name' => 'Bugs', 'config' => ['groupBy' => 'status']]);

        $this->seedOldBoardViewsAndConvert();

        $this->assertSame(0, TaskSavedView::query()->whereNotNull('board')->count());
        $shared = TaskSavedView::query()->where('shared', true)->orderBy('position')->get()->keyBy('name');
        $this->assertSame(['Visão 360°', 'Sprint atual', 'Suporte', 'Épicos', 'Bug prod.', 'Melhorias', 'Retrabalho', 'Roadmap', 'Backlog'], $shared->keys()->all());
        $this->assertSame(['allBoards' => true, 'groupBy' => 'board'], $shared['Visão 360°']->config);
        $this->assertSame([['column' => 'sprints', 'operator' => 'is', 'value' => ['current']], ['column' => 'board', 'operator' => 'is', 'value' => ['tarefas']]],
            $shared['Sprint atual']->config['filter']['rules']);
        $this->assertSame([['column' => 'board', 'operator' => 'is', 'value' => ['funil']]], $shared['Roadmap']->config['filter']['rules']);
        $this->assertSame([['column' => 'type', 'operator' => 'is', 'value' => ['Bug']], ['column' => 'board', 'operator' => 'is', 'value' => ['funil']]],
            $legacy->fresh()->config['filter']['rules']);
        $this->assertSame('and', $either->fresh()->config['filter']['conjunction']);
        $this->assertSame(['column' => 'board', 'operator' => 'is', 'value' => ['backlog']], $either->fresh()->config['filter']['rules'][0]);
        $this->assertEqualsCanonicalizing(['Bugs', 'Bugs (Funil)'], TaskSavedView::query()->where('user_id', $owner->id)->where('name', 'like', 'Bugs%')->pluck('name')->all());
    }

    public function test_converted_board_view_still_lists_only_its_board(): void
    {
        $this->seedOldBoardViewsAndConvert();
        $demand = Task::factory()->create(['board' => TaskBoard::Funnel]);
        Task::factory()->create(['board' => TaskBoard::Tasks]);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create());

        $roadmap = collect($this->getJson('/api/task-saved-views')->assertOk()->json('views'))->firstWhere('name', 'Roadmap');
        $ids = $this->getJson('/api/tasks?'.http_build_query(['filter' => json_encode($roadmap['config']['filter'])]))->assertOk()->json('tasks.*.id');

        $this->assertNull($roadmap['board']);
        $this->assertSame([$demand->id], $ids);
    }

    public function test_quick_filter_views_keep_using_fixed_fields_or_custom_columns(): void
    {
        $rework = BoardColumn::factory()->create(['key' => 'retrabalho_monday', 'label' => 'Retrabalho', 'type' => BoardColumnType::Checkbox]);
        $this->seedOldBoardViewsAndConvert();
        $bug = Task::factory()->create(['production_bug' => true]);
        Task::factory()->create(['production_bug' => true, 'board' => TaskBoard::Backlog]);
        Task::factory()->create(['production_bug' => false, 'rework' => true]);
        $redone = Task::factory()->create();
        TaskCustomValue::factory()->for($redone)->create(['board_column_id' => $rework->id, 'value' => true, 'value_text' => '1']);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create());

        $views = collect($this->getJson('/api/task-saved-views')->assertOk()->json('views'))->keyBy('name');
        $ids = fn (string $name): array => $this->getJson('/api/tasks?'.http_build_query(['filter' => json_encode($views[$name]['config']['filter'])]))
            ->assertOk()->json('tasks.*.id');

        $this->assertSame('newFeature', $views['Melhorias']['config']['filter']['rules'][0]['column']);
        $this->assertSame([$bug->id], $ids('Bug prod.'));
        $this->assertSame([$redone->id], $ids('Retrabalho'));
    }

    public function test_listing_shows_every_default_view_in_team_order_and_only_the_users_own_personal_views(): void
    {
        $viewer = User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view'])->create();
        $second = TaskSavedView::factory()->shared(2)->create(['name' => 'QA']);
        $first = TaskSavedView::factory()->shared(1)->create(['name' => 'Sprint ativo']);
        $minePersonal = TaskSavedView::factory()->for($viewer)->create(['name' => 'Minha', 'position' => 0]);
        TaskSavedView::factory()->create(['name' => 'Visão de outra pessoa']);

        $this->actingAs($viewer)->getJson('/api/task-saved-views')
            ->assertOk()
            ->assertJsonPath('views.*.id', [$first->id, $second->id, $minePersonal->id])
            ->assertJsonPath('views.0.board', null)
            ->assertJsonPath('views.0.can.edit', false)
            ->assertJsonPath('views.2.can.edit', true)
            ->assertJsonPath('canManageDefaultViews', false)
            ->assertDontSee('Visão de outra pessoa');
    }

    public function test_default_view_that_filters_boards_is_shown_only_to_who_can_view_tasks(): void
    {
        TaskSavedView::factory()->shared()->create(['name' => 'Roadmap', 'config' => ['filter' => ['conjunction' => 'and', 'rules' => [['column' => 'board', 'operator' => 'is', 'value' => ['funil']]]]]]);
        TaskSavedView::factory()->shared(1)->create(['name' => 'Tudo']);

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view'])->create())
            ->getJson('/api/task-saved-views')->assertOk()->assertJsonPath('views.*.name', ['Roadmap', 'Tudo']);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withTaskPermissions([])->create())
            ->getJson('/api/task-saved-views')->assertOk()->assertJsonPath('views.*.name', ['Tudo']);
    }

    public function test_user_saves_a_personal_view_with_filters_mode_and_configuration(): void
    {
        $user = User::factory()->create();
        $config = [
            'filter' => ['conjunction' => 'or', 'rules' => [['column' => 'status', 'operator' => 'is', 'value' => ['Fazendo']]]],
            'people' => [$user->id], 'hiddenColumns' => ['client', 'custom:origem'], 'groupBy' => 'sprints',
            'sort' => ['key' => 'priority', 'direction' => 'desc'], 'columnOrder' => ['name', 'custom:tarefas:origem', 'status'],
        ];

        $this->actingAs($user)->postJson('/api/task-saved-views', ['name' => 'Bugs da sprint', 'mode' => 'list', 'filters' => ['type' => 'Bug', 'direction' => 'desc'], 'config' => $config])
            ->assertCreated()
            ->assertJsonPath('view.shared', false)
            ->assertJsonPath('view.board', null)
            ->assertJsonPath('view.mode', 'list')
            ->assertJsonPath('view.filters.direction', 'desc')
            ->assertJsonPath('view.config.columnOrder', ['name', 'custom:tarefas:origem', 'status']);
        $this->postJson('/api/task-saved-views', ['name' => 'Padrão'])->assertCreated()->assertJsonPath('view.mode', 'board');

        $this->assertDatabaseHas('task_saved_views', ['user_id' => $user->id, 'name' => 'Bugs da sprint', 'board' => null, 'shared' => false]);
    }

    /**
     * Contrato de UI da tela Tarefas (AGENTS.md): a largura das colunas arrastada no cabeçalho fica na visão e no
     * rascunho da pessoa, como a ordem das colunas.
     */
    public function test_column_widths_are_kept_in_the_view_and_in_the_draft(): void
    {
        $user = User::factory()->create();
        $widths = ['name' => 420, 'custom:origem' => 90];

        $view = $this->actingAs($user)->postJson('/api/task-saved-views', ['name' => 'Larguras', 'mode' => 'list', 'config' => ['columnWidths' => $widths]])
            ->assertCreated()
            ->assertJsonPath('view.config.columnWidths', $widths)
            ->json('view');
        $this->putJson("/api/task-saved-views/{$view['id']}/draft", ['mode' => 'list', 'config' => ['columnWidths' => ['status' => 200]]])
            ->assertOk()->assertJsonPath('draft.config.columnWidths', ['status' => 200]);
        $this->putJson("/api/task-saved-views/{$view['id']}/draft", ['mode' => 'list', 'config' => ['columnWidths' => ['status' => 'largo']]])
            ->assertUnprocessable()->assertJsonValidationErrors('config.columnWidths.status');
    }

    /** Arquivadas com três opções; o booleano das visões antigas vira "only" (true) ou "active" (false). */
    public function test_archived_filter_keeps_three_modes_and_converts_the_old_boolean(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson('/api/task-saved-views', ['name' => 'Todas', 'config' => ['archived' => 'all']])->assertCreated()->assertJsonPath('view.config.archived', 'all');
        $this->postJson('/api/task-saved-views', ['name' => 'Antiga', 'config' => ['archived' => true]])->assertCreated()->assertJsonPath('view.config.archived', 'only');
        $this->postJson('/api/task-saved-views', ['name' => 'Antiga 2', 'config' => ['archived' => false]])->assertCreated()->assertJsonPath('view.config.archived', 'active');
        $this->postJson('/api/task-saved-views', ['name' => 'Ruim', 'config' => ['archived' => 'algumas']])->assertUnprocessable()->assertJsonValidationErrors('config.archived');
    }

    /** Depois de todas as migrations das visões, a tela lista só as seis visões padrão, nesta ordem. */
    public function test_default_views_are_the_six_of_the_status_simplification_in_order(): void
    {
        $this->seedOldBoardViewsAndConvert();
        foreach (['2026_12_15_142000_unify_task_flow_into_single_board', '2026_12_17_110000_set_six_default_task_views'] as $migration) {
            (require database_path("migrations/{$migration}.php"))->up();
        }

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view'])->create())
            ->getJson('/api/task-saved-views')->assertOk()
            ->assertJsonPath('views.*.name', ['Visão 360°', 'Triagem', 'Roadmap', 'Backlog', 'Sprint atual', 'Suporte']);
    }

    public function test_invalid_names_filters_and_configuration_are_rejected(): void
    {
        $user = User::factory()->managesDefaultViews()->create();
        TaskSavedView::factory()->for($user)->create(['name' => 'Altas']);
        TaskSavedView::factory()->create(['name' => 'Da outra pessoa']);
        TaskSavedView::factory()->shared()->create(['name' => 'Suporte']);
        $this->actingAs($user);

        $this->postJson('/api/task-saved-views', ['name' => 'Altas'])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'Já existe uma visão com esse nome.']);
        $this->postJson('/api/task-saved-views', ['name' => 'Suporte', 'shared' => true])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/task-saved-views', ['name' => 'Da outra pessoa'])->assertCreated();
        $this->postJson('/api/task-saved-views', ['name' => 'Suporte'])->assertCreated();
        $this->postJson('/api/task-saved-views', ['name' => 'Estranha', 'filters' => ['status' => 'x']])
            ->assertUnprocessable()->assertJsonValidationErrors(['filters' => 'Filtro desconhecido na visão.']);
        $this->postJson('/api/task-saved-views', ['name' => 'Modo', 'mode' => 'galeria'])->assertUnprocessable()->assertJsonValidationErrors('mode');
        $this->postJson('/api/task-saved-views', ['name' => 'Ruim', 'config' => ['filter' => ['rules' => [['column' => 'senha', 'operator' => 'is', 'value' => 'x']]]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['config.filter' => 'Coluna desconhecida no filtro: senha.']);
        $this->postJson('/api/task-saved-views', ['name' => 'Ruim', 'config' => ['cor' => 'azul']])->assertUnprocessable()->assertJsonValidationErrors('config');
    }

    public function test_owner_updates_reorders_and_deletes_personal_views(): void
    {
        $user = User::factory()->create();
        $first = TaskSavedView::factory()->for($user)->create(['position' => 0]);
        $second = TaskSavedView::factory()->for($user)->create(['position' => 1]);
        $this->actingAs($user);

        $this->patchJson("/api/task-saved-views/{$first->id}", ['filters' => ['assignee' => $user->id], 'mode' => 'list'])
            ->assertOk()->assertJsonPath('view.filters.assignee', $user->id)->assertJsonPath('view.mode', 'list');
        $this->postJson('/api/task-saved-views/reorder', ['ids' => [$second->id, $first->id]])->assertOk();
        $this->deleteJson("/api/task-saved-views/{$second->id}")->assertOk();

        $this->assertSame(1, $first->fresh()->position);
        $this->assertModelMissing($second);
    }

    public function test_someone_else_cannot_see_change_duplicate_or_draft_a_personal_view(): void
    {
        $view = TaskSavedView::factory()->create(['filters' => ['priority' => 'Alta']]);
        $this->actingAs(User::factory()->managesDefaultViews()->create());

        $this->patchJson("/api/task-saved-views/{$view->id}", ['filters' => []])->assertForbidden();
        $this->deleteJson("/api/task-saved-views/{$view->id}")->assertForbidden();
        $this->postJson("/api/task-saved-views/{$view->id}/duplicate")->assertForbidden();
        $this->putJson("/api/task-saved-views/{$view->id}/draft", ['mode' => 'list', 'config' => ['groupBy' => 'status']])->assertForbidden();
        $this->postJson('/api/task-saved-views/reorder', ['ids' => [$view->id]])->assertUnprocessable();
        $this->putJson('/api/task-view-preferences', ['defaultViewId' => $view->id])->assertUnprocessable();

        $this->assertSame(['priority' => 'Alta'], $view->fresh()->filters);
    }

    public function test_without_the_permission_default_views_cannot_be_created_changed_reordered_or_deleted(): void
    {
        $user = User::factory()->canUpdateItems()->create();
        $view = TaskSavedView::factory()->shared()->create(['name' => 'Backlog']);
        $own = TaskSavedView::factory()->for($user)->create();
        $this->actingAs($user);

        $this->postJson('/api/task-saved-views', ['name' => 'QA', 'shared' => true])->assertForbidden();
        $this->patchJson("/api/task-saved-views/{$view->id}", ['name' => 'Outro'])->assertForbidden();
        $this->deleteJson("/api/task-saved-views/{$view->id}")->assertForbidden();
        $this->postJson('/api/task-saved-views/reorder', ['ids' => [$view->id]])->assertForbidden();
        $this->patchJson("/api/task-saved-views/{$own->id}", ['shared' => true])->assertForbidden();

        $this->assertSame('Backlog', $view->fresh()->name);
        $this->assertFalse($own->fresh()->shared);
    }

    public function test_manager_creates_changes_reorders_and_deletes_default_views(): void
    {
        $first = TaskSavedView::factory()->shared(0)->create();
        $second = TaskSavedView::factory()->shared(1)->create();
        $manager = User::factory()->withTaskPermissions(['view'])->managesDefaultViews()->create();
        $own = TaskSavedView::factory()->for($manager)->create();
        $this->actingAs($manager);

        $this->getJson('/api/task-saved-views')->assertOk()->assertJsonPath('canManageDefaultViews', true)->assertJsonPath('views.0.can.edit', true);
        $this->postJson('/api/task-saved-views', ['name' => 'Equipe', 'shared' => true, 'mode' => 'list'])
            ->assertCreated()->assertJsonPath('view.shared', true)->assertJsonPath('view.position', 2)->assertJsonPath('view.owner.id', $manager->id);
        $this->patchJson("/api/task-saved-views/{$first->id}", ['config' => ['groupBy' => 'status']])->assertOk()->assertJsonPath('view.config.groupBy', 'status');
        $this->postJson('/api/task-saved-views/reorder', ['ids' => [$second->id, $first->id]])->assertOk();
        $this->postJson('/api/task-saved-views/reorder', ['ids' => [$second->id, $own->id]])->assertUnprocessable();
        $this->patchJson("/api/task-saved-views/{$own->id}", ['shared' => true])->assertOk()->assertJsonPath('view.shared', true)->assertJsonPath('view.position', 3);
        $this->patchJson("/api/task-saved-views/{$first->id}", ['shared' => false])->assertUnprocessable()->assertJsonValidationErrors('shared');
        $this->deleteJson("/api/task-saved-views/{$second->id}")->assertOk();

        $this->assertSame(1, $first->fresh()->position);
        $this->assertModelMissing($second);
    }

    public function test_permission_requires_the_tasks_screen(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Dashboard)->managesDefaultViews()->create())
            ->getJson('/api/task-saved-views')->assertForbidden();
        $this->assertFalse(User::factory()->withScreens(Screen::Dashboard)->managesDefaultViews()->create()->canManageDefaultViews());
    }

    public function test_any_view_the_user_sees_is_duplicated_as_a_personal_copy(): void
    {
        $view = TaskSavedView::factory()->shared()->create(['name' => 'Suporte', 'mode' => 'list', 'config' => ['groupBy' => 'sprints']]);
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->postJson("/api/task-saved-views/{$view->id}/duplicate")->assertCreated()
            ->assertJsonPath('view.name', 'Suporte (cópia)')
            ->assertJsonPath('view.shared', false)
            ->assertJsonPath('view.mode', 'list')
            ->assertJsonPath('view.config.groupBy', 'sprints')
            ->assertJsonPath('view.can.edit', true);
        $this->postJson("/api/task-saved-views/{$view->id}/duplicate")->assertCreated()->assertJsonPath('view.name', 'Suporte (cópia) 2');

        $this->assertSame(2, TaskSavedView::query()->where('user_id', $user->id)->where('shared', false)->count());
        $this->assertSame(['groupBy' => 'sprints'], $view->fresh()->config);
    }

    public function test_tasks_screen_opens_the_pinned_view_then_the_last_used_then_the_first_default(): void
    {
        $user = User::factory()->create();
        $first = TaskSavedView::factory()->shared(0)->create();
        $other = TaskSavedView::factory()->shared(1)->create();
        $mine = TaskSavedView::factory()->for($user)->create();
        $this->actingAs($user);

        $this->getJson('/api/task-saved-views')->assertJsonPath('preferences.initialViewId', $first->id);
        $this->putJson('/api/task-view-preferences', ['lastViewId' => $mine->id])->assertOk();
        $this->getJson('/api/task-saved-views')->assertJsonPath('preferences.initialViewId', $mine->id);
        $this->putJson('/api/task-view-preferences', ['defaultViewId' => $other->id])->assertOk();
        $this->putJson('/api/task-view-preferences', ['lastViewId' => $mine->id])->assertOk();
        $this->getJson('/api/task-saved-views')
            ->assertJsonPath('preferences', ['defaultViewId' => $other->id, 'lastViewId' => $mine->id, 'initialViewId' => $other->id]);
        $this->putJson('/api/task-view-preferences', ['defaultViewId' => null])->assertOk();
        $this->getJson('/api/task-saved-views')->assertJsonPath('preferences.initialViewId', $mine->id);
    }

    public function test_tasks_screen_falls_back_to_the_first_default_view_when_the_remembered_views_are_gone(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view'])->create();
        $first = TaskSavedView::factory()->shared(0)->create();
        $hidden = TaskSavedView::factory()->shared(1)->create(['config' => ['filter' => ['rules' => [['column' => 'board', 'operator' => 'is', 'value' => ['funil']]]]]]);
        $mine = TaskSavedView::factory()->for($user)->create();
        $this->actingAs($user);
        $this->putJson('/api/task-view-preferences', ['defaultViewId' => $hidden->id, 'lastViewId' => $mine->id])->assertOk();

        $mine->delete();
        $user->update(['task_permissions' => []]);

        $this->getJson('/api/task-saved-views')
            ->assertJsonPath('preferences', ['defaultViewId' => null, 'lastViewId' => null, 'initialViewId' => $first->id]);
    }

    public function test_unsaved_adjustments_stay_with_the_person_without_changing_the_default_view(): void
    {
        $view = TaskSavedView::factory()->shared()->create(['mode' => 'list', 'config' => ['groupBy' => 'status']]);
        $user = User::factory()->create();
        $colleague = User::factory()->create();
        $this->actingAs($user);

        $this->putJson("/api/task-saved-views/{$view->id}/draft", ['mode' => 'board', 'config' => ['groupBy' => 'type', 'hiddenColumns' => ['custom:tarefas:origem']]])
            ->assertOk()->assertJsonPath('draft.config.groupBy', 'type');
        $this->putJson("/api/task-saved-views/{$view->id}/draft", ['mode' => 'list', 'config' => ['groupBy' => 'priority']])->assertOk();
        $this->getJson('/api/task-saved-views')
            ->assertJsonPath('drafts', [['viewId' => $view->id, 'mode' => 'list', 'config' => ['groupBy' => 'priority'], 'updatedAt' => $view->drafts()->first()->updated_at->toIso8601String()]])
            ->assertJsonPath('views.0.config.groupBy', 'status');
        $this->actingAs($colleague)->getJson('/api/task-saved-views')->assertJsonPath('drafts', []);

        $this->actingAs($user)->deleteJson("/api/task-saved-views/{$view->id}/draft")->assertOk();
        $this->getJson('/api/task-saved-views')->assertJsonPath('drafts', []);
        $this->assertSame(['groupBy' => 'status'], $view->fresh()->config);
    }

    public function test_saving_the_view_clears_only_the_savers_adjustments(): void
    {
        $user = User::factory()->create();
        $colleague = User::factory()->create();
        $view = TaskSavedView::factory()->for($user)->create();
        $this->actingAs($user)->putJson("/api/task-saved-views/{$view->id}/draft", ['mode' => 'list', 'config' => ['groupBy' => 'type']])->assertOk();
        $shared = TaskSavedView::factory()->shared()->create();
        $this->actingAs($colleague)->putJson("/api/task-saved-views/{$shared->id}/draft", ['mode' => 'list', 'config' => ['groupBy' => 'type']])->assertOk();
        $this->actingAs($user)->putJson("/api/task-saved-views/{$shared->id}/draft", ['mode' => 'list', 'config' => ['groupBy' => 'type']])->assertOk();

        $this->patchJson("/api/task-saved-views/{$view->id}", ['mode' => 'list', 'config' => ['groupBy' => 'type']])->assertOk();

        $this->assertSame(0, $view->drafts()->count());
        $this->assertSame(2, $shared->drafts()->count());
    }

    public function test_unsaved_adjustments_are_validated_like_the_view(): void
    {
        $view = TaskSavedView::factory()->shared()->create();
        $this->actingAs(User::factory()->create());

        $this->putJson("/api/task-saved-views/{$view->id}/draft", ['mode' => 'galeria', 'config' => []])->assertUnprocessable()->assertJsonValidationErrors(['mode', 'config']);
        $this->putJson("/api/task-saved-views/{$view->id}/draft", ['mode' => 'list', 'config' => ['cor' => 'azul']])->assertUnprocessable()->assertJsonValidationErrors('config');
    }

    public function test_views_require_the_tasks_screen(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Dashboard)->create())
            ->getJson('/api/task-saved-views')->assertForbidden();
    }
}
