<?php

namespace Tests\Feature;

use App\Models\BoardAutomation;
use App\Models\TaskAutomationRun;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BoardAutomationApiTest extends TestCase
{
    use RefreshDatabase;

    private function viewer(): User
    {
        return User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view'])->create();
    }

    private function editor(): User
    {
        return User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view', 'edit'])->create();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'name' => 'Implementado avisa o time',
            'trigger' => ['type' => 'status_changed', 'to' => ['Implementado']],
            'conditions' => [['field' => 'type', 'operator' => 'equals', 'value' => 'Bug']],
            'actions' => [['type' => 'set_field', 'field' => 'completed_on', 'value' => '@today']],
            ...$overrides,
        ];
    }

    public function test_viewer_lists_every_rule_with_the_builder_catalog_but_cannot_manage(): void
    {
        TaskFieldOption::query()->create(['board' => null, 'field' => 'status', 'label' => 'Implementado', 'position' => 1]);

        $response = $this->actingAs($this->viewer())->getJson('/api/board-automations')
            ->assertOk()
            ->assertJsonPath('canManage', false)
            ->assertJsonCount(BoardAutomation::query()->count(), 'automations')
            ->assertJsonPath('catalog.fields.0.value', 'status')
            ->assertJsonPath('catalog.fields.0.options', ['Implementado'])
            ->assertJsonPath('catalog.stages', [
                ['value' => 'funil', 'label' => 'Nova Demanda / formulário'],
                ['value' => 'tarefas', 'label' => 'Task criada na lista'],
            ])
            ->assertJsonMissingPath('board')
            ->assertJsonMissingPath('catalog.boards');

        $demandRule = collect($response->json('automations'))->firstWhere('name', 'Demanda nova entra como Novo');
        $this->assertSame(['type' => 'task_created', 'stage' => 'funil'], $demandRule['trigger']);
        $this->assertArrayNotHasKey('board', $demandRule);
    }

    public function test_listing_requires_viewing_tasks(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withTaskPermissions([])->create())->getJson('/api/board-automations')->assertForbidden();
        $this->actingAs(User::factory()->withScreens(Screen::Dashboard)->create())->getJson('/api/board-automations')->assertForbidden();
    }

    public function test_board_editor_creates_a_rule_with_clean_values(): void
    {
        $editor = $this->editor();

        $this->actingAs($editor)->postJson('/api/board-automations', $this->payload(['actions' => [
            ['type' => 'set_field', 'field' => 'rework', 'value' => 'true'],
            ['type' => 'notify', 'users' => [$editor->id], 'assignees' => true, 'message' => ' Conferir '],
        ]]))->assertCreated()
            ->assertJsonPath('automation.enabled', true)
            ->assertJsonPath('automation.runsCount', 0)
            ->assertJsonPath('automation.trigger.on_create', false);

        $rule = BoardAutomation::query()->where('name', 'Implementado avisa o time')->sole();
        $this->assertSame($editor->id, $rule->created_by);
        $this->assertSame(TaskBoard::Tasks, $rule->board);
        $this->assertSame([['type' => 'set_field', 'field' => 'rework', 'value' => true], ['type' => 'notify', 'users' => [$editor->id], 'assignees' => true, 'actor' => false, 'message' => 'Conferir']], $rule->actions);
        $this->assertGreaterThan(BoardAutomation::query()->where('id', '!=', $rule->id)->max('position'), $rule->position);
    }

    public function test_task_created_rule_keeps_where_the_task_is_born_and_other_triggers_ignore_the_old_board(): void
    {
        $admin = User::factory()->withScreens(Screen::RawData, Screen::Settings)->withTaskPermissions(['view'])->create();
        $this->actingAs($admin);

        $demand = $this->postJson('/api/board-automations', $this->payload(['name' => 'Demanda', 'trigger' => ['type' => 'task_created', 'stage' => 'funil']]))
            ->assertCreated()->assertJsonPath('automation.trigger', ['type' => 'task_created', 'stage' => 'funil'])->json('automation.id');
        $this->assertSame(TaskBoard::Funnel, BoardAutomation::query()->find($demand)->board);
        $this->assertSame(['type' => 'task_created'], BoardAutomation::query()->find($demand)->trigger);

        $listed = $this->postJson('/api/board-automations', $this->payload(['name' => 'Na lista', 'trigger' => ['type' => 'task_created']]))
            ->assertCreated()->assertJsonPath('automation.trigger.stage', 'tarefas')->json('automation.id');
        $this->assertSame(TaskBoard::Tasks, BoardAutomation::query()->find($listed)->board);

        $legacy = $this->postJson('/api/board-automations', $this->payload(['name' => 'Cliente antigo', 'board' => 'funil']))->assertCreated()->json('automation.id');
        $this->assertSame(TaskBoard::Tasks, BoardAutomation::query()->find($legacy)->board, 'Fora do "task criada", a regra vale para todas as tasks.');

        $this->patchJson("/api/board-automations/{$demand}", ['trigger' => ['type' => 'task_created']])->assertOk()->assertJsonPath('automation.trigger.stage', 'funil');
        $this->patchJson("/api/board-automations/{$demand}", ['trigger' => ['type' => 'task_created', 'stage' => 'tarefas']])->assertOk()->assertJsonPath('automation.trigger.stage', 'tarefas');
        $this->patchJson("/api/board-automations/{$demand}", ['trigger' => ['type' => 'status_changed', 'to' => ['Implementado']]])->assertOk()->assertJsonMissingPath('automation.trigger.stage');
        $this->assertSame(TaskBoard::Tasks, BoardAutomation::query()->find($demand)->board);

        $this->postJson('/api/board-automations', $this->payload(['trigger' => ['type' => 'task_created', 'stage' => 'inventada']]))
            ->assertUnprocessable()->assertJsonValidationErrors(['trigger.stage' => 'Escolha onde a task nasce: Nova Demanda / formulário ou task criada na lista.']);
    }

    public function test_viewer_cannot_create_change_duplicate_or_delete(): void
    {
        $viewer = $this->viewer();
        $rule = BoardAutomation::factory()->create();
        $this->actingAs($viewer);

        $this->postJson('/api/board-automations', $this->payload())->assertForbidden();
        $this->patchJson("/api/board-automations/{$rule->id}", ['enabled' => false])->assertForbidden();
        $this->postJson("/api/board-automations/{$rule->id}/duplicate")->assertForbidden();
        $this->deleteJson("/api/board-automations/{$rule->id}")->assertForbidden();
        $this->assertTrue($rule->fresh()->enabled);
    }

    public function test_values_are_checked_against_the_board_options_and_the_action_type(): void
    {
        TaskFieldOption::query()->create(['board' => null, 'field' => 'status', 'label' => 'Implementado', 'position' => 1]);
        $this->actingAs($this->editor());

        $this->postJson('/api/board-automations', $this->payload(['trigger' => ['type' => 'status_changed', 'to' => ['Inventado']]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['trigger.to' => 'O status "Inventado" não é uma opção válida.']);
        $this->postJson('/api/board-automations', $this->payload(['actions' => [['type' => 'set_field', 'field' => 'status', 'value' => 'Inventado']]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['actions.0' => '"Inventado" não é uma opção válida de Status.']);
        $this->postJson('/api/board-automations', $this->payload(['actions' => [['type' => 'move_board', 'board' => 'backlog']]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['actions.0.type' => 'Ação desconhecida.']);
        $this->postJson('/api/board-automations', $this->payload(['actions' => [['type' => 'set_field', 'field' => 'estimate_hours', 'value' => 'muito']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('actions.0');
        $this->postJson('/api/board-automations', $this->payload(['actions' => [['type' => 'notify']]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['actions.0' => 'Escolha quem notificar.']);
        $this->postJson('/api/board-automations', $this->payload(['conditions' => [['field' => 'type', 'operator' => 'equals']]]))
            ->assertUnprocessable()->assertJsonValidationErrors('conditions.0.value');
        $this->postJson('/api/board-automations', $this->payload(['actions' => []]))->assertUnprocessable()->assertJsonValidationErrors('actions');
    }

    public function test_editor_toggles_duplicates_and_deletes_a_rule(): void
    {
        $rule = BoardAutomation::factory()->create(['name' => 'Prioridade alta', 'runs_count' => 4]);
        $this->actingAs($this->editor());

        $this->patchJson("/api/board-automations/{$rule->id}", ['enabled' => false])->assertOk()->assertJsonPath('automation.enabled', false);
        $copy = $this->postJson("/api/board-automations/{$rule->id}/duplicate")->assertCreated()
            ->assertJsonPath('automation.name', 'Prioridade alta (cópia)')
            ->assertJsonPath('automation.enabled', false)
            ->assertJsonPath('automation.runsCount', 0)
            ->json('automation');
        $this->assertSame($rule->actions, BoardAutomation::query()->find($copy['id'])->actions);

        $this->deleteJson("/api/board-automations/{$rule->id}")->assertOk();
        $this->assertDatabaseMissing('board_automations', ['id' => $rule->id]);
    }

    public function test_list_shows_the_last_error_and_the_runs_log(): void
    {
        $rule = BoardAutomation::factory()->create();
        TaskAutomationRun::query()->create(['automation_id' => $rule->id, 'status' => 'erro', 'message' => 'Nenhuma sprint em andamento para adicionar a task.', 'ran_at' => now()->subHour()]);
        TaskAutomationRun::query()->create(['automation_id' => $rule->id, 'status' => 'ok', 'ran_at' => now()]);
        $this->actingAs($this->viewer());

        $list = $this->getJson('/api/board-automations')->assertOk()->json('automations');
        $this->assertSame('Nenhuma sprint em andamento para adicionar a task.', collect($list)->firstWhere('id', $rule->id)['lastError']['message']);
        $this->getJson("/api/board-automations/{$rule->id}/runs")->assertOk()->assertJsonCount(2, 'runs')->assertJsonPath('runs.0.status', 'ok');
    }
}
