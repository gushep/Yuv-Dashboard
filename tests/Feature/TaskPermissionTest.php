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

class TaskPermissionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Rotas de exemplo protegidas como as rotas de tasks: pelo gate `task-action` (inclusive na forma antiga, com o
     * quadro) e pela TaskPolicy.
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

        foreach (TaskAction::cases() as $action) {
            $this->assertSame(in_array($action->value, $allowed, true), $user->can('task-action', $action), $action->value);
        }
    }

    public function test_every_task_action_requires_the_tasks_screen(): void
    {
        $user = User::factory()->withScreens(Screen::Dashboard)->canUpdateItems()->create();

        $this->assertFalse($user->can('task-action', 'view'));
        $this->assertFalse($user->can('view', Task::factory()->create()));
    }

    public function test_old_board_and_action_format_ignores_the_board_and_unknown_action_is_refused(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view', 'create'])->create();

        $this->assertTrue($user->can('task-action', ['funil', 'create']));
        $this->assertTrue($user->can('task-action', [TaskBoard::Tasks, TaskAction::Create]));
        $this->assertFalse($user->can('task-action', ['funil', 'edit']));
        $this->assertFalse($user->can('task-action', 'aprovar'));
    }

    public function test_policy_uses_the_single_set_for_tasks_of_every_board(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view', 'edit', 'comment'])->create();

        foreach (TaskBoard::cases() as $board) {
            $task = Task::factory()->inBoard($board)->create();
            $this->assertTrue($user->can('view', $task), $board->value);
            $this->assertTrue($user->can('update', $task), $board->value);
            $this->assertTrue($user->can('comment', $task), $board->value);
            $this->assertFalse($user->can('delete', $task), $board->value);
            $this->assertFalse($user->can('archive', $task), $board->value);
        }
        $this->assertTrue($user->can('viewAny', [Task::class, TaskBoard::Tasks]));
        $this->assertFalse($user->can('create', Task::class));
    }

    public function test_deriving_keeps_who_could_already_approve_or_plan(): void
    {
        $reorderer = User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['move', 'create'])->create();
        $editor = User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['edit', 'create'])->create();
        $creatorOnly = User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view', 'create'])->create();
        $task = Task::factory()->inBoard(TaskBoard::Funnel)->create();

        $this->assertTrue($reorderer->can('derive', [$task, TaskBoard::Backlog]), 'Quem aprovava (mover + criar) continua aprovando.');
        $this->assertTrue($reorderer->can('derive', [Task::factory()->inBoard(TaskBoard::Backlog)->create(), TaskBoard::Tasks]));
        $this->assertTrue($editor->can('derive', [$task, TaskBoard::Backlog]));
        $this->assertFalse($creatorOnly->can('derive', [$task, TaskBoard::Backlog]));
    }

    public function test_user_who_could_create_only_in_the_funnel_now_creates_any_task(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view', 'create'])->create());

        $this->postJson('/_test/boards/funil/tasks')->assertCreated();
        $this->postJson('/_test/funil/tasks')->assertCreated();
        $this->postJson('/_test/boards/tarefas/tasks')->assertCreated();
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

    public function test_custom_task_permissions_do_not_change_the_update_items_gate(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->withTaskPermissions(['view'])->create();

        $this->assertTrue(Gate::forUser($user)->allows('update-items'));
        $this->assertFalse($user->can('task-action', TaskAction::Edit));
        $this->assertFalse(Gate::forUser(User::factory()->withScreens(Screen::RawData)->withTaskPermissions(TaskAction::values())->create())->allows('update-items'));
    }

    public function test_admin_sets_the_single_set_and_resets_to_the_profile_default(): void
    {
        $this->actingAs(User::factory()->create());
        $user = User::factory()->withScreens(Screen::RawData)->create();
        $payload = ['name' => $user->name, 'email' => $user->email, 'screens' => ['raw']];

        $this->putJson("/api/users/{$user->id}", [...$payload, 'task_permissions' => ['edit', 'create', 'edit']])
            ->assertOk()
            ->assertJsonPath('user.customTaskPermissions', true)
            ->assertJsonPath('user.taskPermissions', ['view', 'create', 'edit']);
        $user->refresh();
        $this->assertSame(['view', 'create', 'edit'], $user->task_permissions);
        $this->assertTrue($user->can('create', Task::class));
        $this->assertFalse($user->can('task-action', TaskAction::Delete));

        $this->putJson("/api/users/{$user->id}", [...$payload, 'name' => 'Outro Nome'])->assertOk()->assertJsonPath('user.customTaskPermissions', true);

        $this->putJson("/api/users/{$user->id}", [...$payload, 'task_permissions' => null])
            ->assertOk()
            ->assertJsonPath('user.customTaskPermissions', false)
            ->assertJsonPath('user.taskPermissions', ['view', 'comment']);
        $this->assertNull($user->refresh()->task_permissions);
    }

    public function test_listing_sends_the_action_catalog_without_boards(): void
    {
        $this->actingAs(User::factory()->create())->getJson('/api/users')
            ->assertOk()
            ->assertJsonMissingPath('boards')
            ->assertJsonPath('taskActions.1', ['value' => 'create', 'label' => 'Criar'])
            ->assertJsonCount(count(TaskAction::cases()), 'taskActions');
    }

    public function test_task_permissions_reject_unknown_actions_and_the_old_board_map(): void
    {
        $this->actingAs(User::factory()->create());
        $user = User::factory()->create();
        $payload = ['name' => $user->name, 'email' => $user->email, 'screens' => []];

        $this->putJson("/api/users/{$user->id}", [...$payload, 'task_permissions' => ['aprovar']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['task_permissions.0' => 'Ação inválida nas permissões de tasks.']);
        $this->putJson("/api/users/{$user->id}", [...$payload, 'task_permissions' => ['funil' => ['view']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['task_permissions' => 'Informe as permissões de tasks em uma lista.']);

        $this->assertNull($user->refresh()->task_permissions);
    }

    public function test_only_users_screen_can_change_task_permissions(): void
    {
        $user = User::factory()->create();
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create());

        $this->putJson("/api/users/{$user->id}", ['name' => $user->name, 'email' => $user->email, 'screens' => [], 'task_permissions' => ['create']])
            ->assertForbidden();

        $this->assertNull($user->refresh()->task_permissions);
    }
}
