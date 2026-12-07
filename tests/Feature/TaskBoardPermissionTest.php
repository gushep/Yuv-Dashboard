<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use App\Screen;
use App\TaskAction;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TaskBoardPermissionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Rotas de exemplo protegidas como as rotas de tasks devem ser: pelo gate `task-action` e pela TaskPolicy.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['web', 'auth', 'screen:raw'])->group(function () {
            Route::post('/_test/boards/{board}/tasks', fn (string $board) => response()->json(['created' => $board], 201))
                ->middleware('can:create,'.Task::class.',board');
            Route::post('/_test/funil/tasks', fn () => response()->json(['created' => 'funil'], 201))
                ->middleware("can:task-action,'funil','create'");
            Route::put('/_test/tasks/{task}', fn (Task $task) => response()->json(['updated' => $task->id]))
                ->middleware('can:update,task');
            Route::post('/_test/tasks/{task}/comments', fn (Task $task) => response()->json(['commented' => $task->id], 201))
                ->middleware('can:comment,task');
        });
    }

    /**
     * @return array<string, array{0: bool, 1: list<string>}>
     */
    public static function profileDefaults(): array
    {
        return [
            'atualiza cards faz tudo' => [true, TaskAction::values()],
            'demais só veem e comentam' => [false, ['view', 'comment']],
        ];
    }

    /**
     * @param  list<string>  $allowed
     */
    #[DataProvider('profileDefaults')]
    public function test_profile_default_permissions_follow_update_items(bool $canUpdateItems, array $allowed): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->create(['can_update_items' => $canUpdateItems]);

        foreach (TaskBoard::cases() as $board) {
            foreach (TaskAction::cases() as $action) {
                $this->assertSame(in_array($action->value, $allowed, true), $user->can('task-action', [$board, $action]), "{$board->value}/{$action->value}");
            }
        }
    }

    public function test_every_task_action_requires_the_tasks_screen(): void
    {
        $user = User::factory()->withScreens(Screen::Dashboard)->canUpdateItems()->create();

        $this->assertFalse($user->can('task-action', ['funil', 'view']));
        $this->assertFalse($user->can('view', Task::factory()->create()));
    }

    public function test_unknown_board_or_action_is_refused(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create();

        $this->assertTrue($user->can('task-action', ['funil', 'create']));
        $this->assertFalse($user->can('task-action', ['financeiro', 'create']));
        $this->assertFalse($user->can('task-action', ['funil', 'aprovar']));
    }

    public function test_policy_checks_each_action_against_the_task_board(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->withBoardPermissions([
            'funil' => ['view', 'edit', 'archive', 'comment'],
            'backlog' => ['view', 'delete'],
            'tarefas' => [],
        ])->create();
        $funnelTask = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $backlogTask = Task::factory()->inBoard(TaskBoard::Backlog)->create();
        $sprintTask = Task::factory()->inBoard(TaskBoard::Tasks)->create();

        $this->assertTrue($user->can('view', $funnelTask));
        $this->assertTrue($user->can('update', $funnelTask));
        $this->assertTrue($user->can('archive', $funnelTask));
        $this->assertTrue($user->can('comment', $funnelTask));
        $this->assertFalse($user->can('delete', $funnelTask));
        $this->assertTrue($user->can('delete', $backlogTask));
        $this->assertTrue($user->can('restore', $backlogTask));
        $this->assertFalse($user->can('update', $backlogTask));
        $this->assertFalse($user->can('comment', $backlogTask));
        $this->assertFalse($user->can('view', $sprintTask));
        $this->assertTrue($user->can('viewAny', Task::class));
        $this->assertFalse($user->can('viewAny', [Task::class, TaskBoard::Tasks]));
        $this->assertFalse($user->can('create', Task::class));
    }

    public function test_moving_to_another_board_also_requires_create_on_the_target(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->withBoardPermissions([
            'funil' => ['move'],
            'backlog' => ['create'],
            'tarefas' => ['view'],
        ])->create();
        $task = Task::factory()->inBoard(TaskBoard::Funnel)->create();

        $this->assertTrue($user->can('move', $task));
        $this->assertTrue($user->can('move', [$task, TaskBoard::Backlog]));
        $this->assertTrue($user->can('move', [$task, 'funil']));
        $this->assertFalse($user->can('move', [$task, TaskBoard::Tasks]));
        $this->assertFalse($user->can('move', [$task, 'financeiro']));
        $this->assertFalse($user->can('move', Task::factory()->inBoard(TaskBoard::Backlog)->create()));
    }

    public function test_user_allowed_only_on_the_funnel_creates_there_but_not_in_tasks(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['funil' => ['view', 'create']])->create());

        $this->postJson('/_test/boards/funil/tasks')->assertCreated()->assertJsonPath('created', 'funil');
        $this->postJson('/_test/funil/tasks')->assertCreated();
        $this->postJson('/_test/boards/tarefas/tasks')->assertForbidden();
        $this->postJson('/_test/boards/backlog/tasks')->assertForbidden();
    }

    public function test_task_routes_refuse_read_only_users_and_accept_card_updaters(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Backlog)->create();

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create());
        $this->putJson("/_test/tasks/{$task->id}")->assertForbidden();
        $this->postJson("/_test/tasks/{$task->id}/comments")->assertCreated();

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create());
        $this->putJson("/_test/tasks/{$task->id}")->assertOk()->assertJsonPath('updated', $task->id);
    }

    public function test_custom_board_permissions_do_not_change_the_update_items_gate(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->withBoardPermissions(['funil' => ['view']])->create();

        $this->assertTrue(Gate::forUser($user)->allows('update-items'));
        $this->assertFalse($user->can('task-action', ['tarefas', 'edit']));
        $this->assertFalse(Gate::forUser(User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => TaskAction::values()])->create())->allows('update-items'));
    }

    public function test_admin_sets_board_permissions_and_resets_to_the_profile_default(): void
    {
        $this->actingAs(User::factory()->create());
        $user = User::factory()->withScreens(Screen::RawData)->create();
        $payload = ['name' => $user->name, 'email' => $user->email, 'screens' => ['raw']];

        $this->putJson("/api/users/{$user->id}", [...$payload, 'board_permissions' => ['funil' => ['create', 'edit'], 'backlog' => []]])
            ->assertOk()
            ->assertJsonPath('user.customBoardPermissions', true)
            ->assertJsonPath('user.boardPermissions', ['funil' => ['view', 'create', 'edit'], 'backlog' => [], 'tarefas' => []]);
        $user->refresh();
        $this->assertTrue($user->can('task-action', ['funil', 'create']));
        $this->assertFalse($user->can('task-action', ['backlog', 'view']));

        $this->putJson("/api/users/{$user->id}", [...$payload, 'name' => 'Outro Nome'])->assertOk()->assertJsonPath('user.customBoardPermissions', true);

        $this->putJson("/api/users/{$user->id}", [...$payload, 'board_permissions' => null])
            ->assertOk()
            ->assertJsonPath('user.customBoardPermissions', false)
            ->assertJsonPath('user.boardPermissions.tarefas', ['view', 'comment']);
        $this->assertNull($user->refresh()->board_permissions);
    }

    public function test_same_action_in_several_boards_is_saved_and_repeats_within_a_board_are_dropped(): void
    {
        $this->actingAs(User::factory()->create());
        $user = User::factory()->withScreens(Screen::RawData)->create();
        $payload = ['name' => $user->name, 'email' => $user->email, 'screens' => ['raw']];

        $this->putJson("/api/users/{$user->id}", [...$payload, 'board_permissions' => ['funil' => ['view'], 'tarefas' => ['view', 'comment', 'comment']]])
            ->assertOk()
            ->assertJsonPath('user.boardPermissions', ['funil' => ['view'], 'backlog' => [], 'tarefas' => ['view', 'comment']]);

        $this->assertTrue($user->refresh()->can('task-action', ['funil', 'view']));
        $this->assertTrue($user->can('task-action', ['tarefas', 'comment']));
    }

    public function test_listing_sends_the_board_and_action_catalogs(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/users')
            ->assertOk()
            ->assertJsonPath('boards.0', ['value' => 'funil', 'label' => 'Funil de Demandas'])
            ->assertJsonCount(count(TaskBoard::cases()), 'boards')
            ->assertJsonPath('taskActions.1', ['value' => 'create', 'label' => 'Criar'])
            ->assertJsonCount(count(TaskAction::cases()), 'taskActions');
    }

    public function test_board_permissions_reject_unknown_boards_and_actions(): void
    {
        $this->actingAs(User::factory()->create());
        $user = User::factory()->create();
        $payload = ['name' => $user->name, 'email' => $user->email, 'screens' => []];

        $this->putJson("/api/users/{$user->id}", [...$payload, 'board_permissions' => ['financeiro' => ['view']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['board_permissions' => 'Quadro inválido nas permissões dos quadros.']);
        $this->putJson("/api/users/{$user->id}", [...$payload, 'board_permissions' => ['funil' => ['aprovar']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['board_permissions.funil.0' => 'Ação inválida nas permissões dos quadros.']);

        $this->assertNull($user->refresh()->board_permissions);
    }

    public function test_only_users_screen_can_change_board_permissions(): void
    {
        $user = User::factory()->create();
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create());

        $this->putJson("/api/users/{$user->id}", ['name' => $user->name, 'email' => $user->email, 'screens' => [], 'board_permissions' => ['funil' => ['create']]])
            ->assertForbidden();

        $this->assertNull($user->refresh()->board_permissions);
    }
}
