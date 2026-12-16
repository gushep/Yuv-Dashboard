<?php

namespace Tests\Feature;

use App\Models\Epic;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class KanbanScreenTest extends TestCase
{
    use RefreshDatabase;

    public function test_tasks_screen_is_the_full_board_when_the_tasks_live_in_metrics(): void
    {
        config(['metrics.tasks_source' => 'metrics']);

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())
            ->get('/tarefas')->assertOk()
            ->assertSee('id="page-raw"', false)
            ->assertSee('id="kb-body"', false)
            ->assertDontSee('id="kb-board"', false)
            ->assertDontSee('id="raw-tabs"', false)
            ->assertDontSee('id="nav-quadros"', false)
            ->assertSee(asset('kanban.js'), false);
    }

    public function test_tasks_screen_keeps_the_monday_list_when_the_tasks_come_from_monday(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())
            ->get('/tarefas')->assertOk()
            ->assertSee('id="raw-tabs"', false)
            ->assertDontSee('id="kb-board"', false);
    }

    public function test_old_boards_address_redirects_to_the_tasks_screen_keeping_the_query(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())
            ->get('/quadros?task=12&board=funil')
            ->assertStatus(301)
            ->assertRedirect('/tarefas?task=12&board=funil');
    }

    public function test_old_boards_sprint_address_keeps_the_task_query_and_accepts_only_numeric_sprints(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create());

        $this->get('/quadros/18?task=12&board=funil')->assertStatus(301)
            ->assertRedirect('/tarefas?task=12&board=funil&sprint=18');
        $this->get('/quadros/18?sprint=19&task=12')->assertRedirect('/tarefas?sprint=19&task=12');
        $this->get('/quadros/invalida')->assertNotFound();
    }

    public function test_board_apis_require_the_tasks_screen(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Dashboard)->create())
            ->getJson('/api/task-field-options')->assertForbidden();
        $this->getJson('/api/board-automations?board=tarefas')->assertForbidden();
    }

    public function test_options_bring_the_board_statuses_as_columns_and_the_people_and_epics_for_filters(): void
    {
        TaskFieldOption::factory()->create(['label' => 'Aguardando revisão', 'color' => '#fdab3d', 'position' => 1]);
        TaskFieldOption::factory()->create(['label' => 'Nova demanda', 'position' => 0]);
        TaskFieldOption::factory()->create(['board' => 'tarefas', 'label' => 'Antiga de Tarefas']);
        TaskFieldOption::factory()->create(['field' => 'priority', 'label' => 'Alta']);
        $epic = Epic::factory()->create(['name' => 'Portal do cliente']);
        Epic::factory()->create(['name' => 'Épico arquivado', 'archived_at' => now()]);
        $user = User::factory()->create(['name' => 'Ana Souza']);

        $this->actingAs($user)->getJson('/api/task-field-options?board=funil')
            ->assertOk()
            ->assertJsonPath('board', 'funil')
            ->assertJsonPath('fields.status', [['label' => 'Nova demanda', 'color' => null], ['label' => 'Aguardando revisão', 'color' => '#fdab3d']])
            ->assertJsonPath('fields.priority.0.label', 'Alta')
            ->assertJsonPath('users.0', ['id' => $user->id, 'name' => 'Ana Souza', 'initials' => 'AS', 'avatarUrl' => null])
            ->assertJsonPath('epics', [['id' => $epic->id, 'name' => 'Portal do cliente']]);
    }

    public function test_options_send_the_same_single_set_of_permissions_for_every_board(): void
    {
        $user = User::factory()->withTaskPermissions(['view', 'move'])->create();

        $response = $this->actingAs($user)->getJson('/api/task-field-options?board=backlog')->assertOk()
            ->assertJsonPath('can.view', true)->assertJsonPath('can.move', true)
            ->assertJsonPath('can.edit', false)->assertJsonPath('can.create', false)
            ->assertJsonPath('canManageSprints', false);

        $this->assertSame(['funil', 'backlog', 'tarefas'], array_column($response->json('boards'), 'value'));
        foreach ($response->json('boards') as $board) {
            $this->assertSame($response->json('can'), $board['can'], $board['value']);
        }
        $this->actingAs(User::factory()->withTaskPermissions([])->create())->getJson('/api/task-field-options?board=funil')->assertForbidden();
    }

    public function test_user_who_updates_cards_manages_sprints_and_does_everything_on_the_board(): void
    {
        $this->actingAs(User::factory()->canUpdateItems()->create())
            ->getJson('/api/task-field-options')->assertOk()
            ->assertJsonPath('board', 'tarefas')
            ->assertJsonPath('can.edit', true)->assertJsonPath('can.delete', true)
            ->assertJsonPath('canManageSprints', true);
    }

    public function test_who_had_the_boards_screen_keeps_the_board_through_the_tasks_screen(): void
    {
        $boards = User::factory()->withScreens(Screen::Dashboard)->create();
        $both = User::factory()->withScreens(Screen::RawData)->create();
        $viewer = User::factory()->withScreens(Screen::Dashboard)->create();
        DB::table('users')->where('id', $boards->id)->update(['screens' => json_encode(['dashboard', 'quadros'])]);
        DB::table('users')->where('id', $both->id)->update(['screens' => json_encode(['raw', 'quadros'])]);
        $migration = require database_path('migrations/2026_12_04_100000_merge_boards_screen_into_tasks_screen.php');

        $migration->up();

        $this->assertSame(['dashboard', 'raw'], json_decode(DB::table('users')->where('id', $boards->id)->value('screens'), true));
        $this->assertSame(['raw'], json_decode(DB::table('users')->where('id', $both->id)->value('screens'), true));
        $this->assertTrue($boards->fresh()->canAccessScreen(Screen::RawData));
        $this->assertFalse($viewer->fresh()->canAccessScreen(Screen::RawData));
    }
}
