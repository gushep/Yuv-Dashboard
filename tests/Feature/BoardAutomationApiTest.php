<?php

namespace Tests\Feature;

use App\Models\BoardAutomation;
use App\Models\TaskAutomationRun;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BoardAutomationApiTest extends TestCase
{
    use RefreshDatabase;

    private function viewer(): User
    {
        return User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => ['view']])->create();
    }

    private function editor(): User
    {
        return User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => ['view', 'edit']])->create();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'board' => 'tarefas',
            'name' => 'Implementado avisa o time',
            'trigger' => ['type' => 'status_changed', 'to' => ['Implementado']],
            'conditions' => [['field' => 'type', 'operator' => 'equals', 'value' => 'Bug']],
            'actions' => [['type' => 'set_field', 'field' => 'completed_on', 'value' => '@today']],
            ...$overrides,
        ];
    }

    public function test_viewer_lists_the_board_rules_with_the_builder_catalog_but_cannot_manage(): void
    {
        TaskFieldOption::query()->create(['board' => 'tarefas', 'field' => 'status', 'label' => 'Implementado', 'position' => 1]);

        $this->actingAs($this->viewer())->getJson('/api/board-automations?board=tarefas')
            ->assertOk()
            ->assertJsonPath('canManage', false)
            ->assertJsonPath('automations.0.name', 'Data de início ao entrar em andamento')
            ->assertJsonPath('catalog.fields.0.value', 'status')
            ->assertJsonPath('catalog.fields.0.options', ['Implementado']);
    }

    public function test_listing_requires_viewing_the_board(): void
    {
        $this->actingAs($this->viewer())->getJson('/api/board-automations?board=funil')->assertForbidden();
        $this->actingAs(User::factory()->withScreens(Screen::Dashboard)->create())->getJson('/api/board-automations?board=tarefas')->assertForbidden();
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
        $this->assertSame([['type' => 'set_field', 'field' => 'rework', 'value' => true], ['type' => 'notify', 'users' => [$editor->id], 'assignees' => true, 'actor' => false, 'message' => 'Conferir']], $rule->actions);
        $this->assertGreaterThan(BoardAutomation::query()->where('board', 'tarefas')->where('id', '!=', $rule->id)->max('position'), $rule->position);
    }

    public function test_settings_screen_allows_managing_any_board(): void
    {
        $admin = User::factory()->withScreens(Screen::RawData, Screen::Settings)->withBoardPermissions(['funil' => ['view']])->create();

        $this->actingAs($admin)->postJson('/api/board-automations', $this->payload(['board' => 'funil', 'trigger' => ['type' => 'task_created']]))->assertCreated();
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
        TaskFieldOption::query()->create(['board' => 'tarefas', 'field' => 'status', 'label' => 'Implementado', 'position' => 1]);
        $this->actingAs($this->editor());

        $this->postJson('/api/board-automations', $this->payload(['trigger' => ['type' => 'status_changed', 'to' => ['Inventado']]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['trigger.to' => 'O status "Inventado" não existe no quadro Tarefas.']);
        $this->postJson('/api/board-automations', $this->payload(['actions' => [['type' => 'move_board', 'board' => 'tarefas']]]))
            ->assertUnprocessable()->assertJsonValidationErrors(['actions.0' => 'Escolha um quadro diferente deste para mover.']);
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
        $this->patchJson("/api/board-automations/{$rule->id}", ['board' => 'funil'])->assertUnprocessable()->assertJsonValidationErrors('board');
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

        $list = $this->getJson('/api/board-automations?board=tarefas')->assertOk()->json('automations');
        $this->assertSame('Nenhuma sprint em andamento para adicionar a task.', collect($list)->firstWhere('id', $rule->id)['lastError']['message']);
        $this->getJson("/api/board-automations/{$rule->id}/runs")->assertOk()->assertJsonCount(2, 'runs')->assertJsonPath('runs.0.status', 'ok');
    }
}
