<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TaskFieldOptionSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_admin_manages_options_without_monday(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Settings)->create());
        $payload = ['field' => 'status', 'board' => 'tarefas', 'label' => 'Pronto', 'color' => '#579bfc', 'position' => 2];

        $response = $this->postJson('/api/settings/task-field-options', $payload)->assertCreated();
        $id = $response->json('option.id');
        $this->patchJson("/api/settings/task-field-options/{$id}", [...$payload, 'label' => 'Em revisão', 'position' => 1])->assertOk();
        $this->getJson('/api/settings/task-field-options')->assertOk()->assertJsonFragment(['id' => $id, 'label' => 'Em revisão']);

        $this->assertSame(['Em revisão'], array_column(TaskFieldOption::labels('status', TaskBoard::Tasks), 'label'));
    }

    public function test_archiving_an_option_preserves_existing_tasks_and_their_history(): void
    {
        TaskFieldOption::query()->where('field', 'status')->delete();
        $option = TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => 'Pronto']);
        $task = Task::factory()->create(['status' => 'Pronto']);
        $events = $task->events()->count();
        $this->actingAs(User::factory()->withScreens(Screen::Settings)->create());

        $this->postJson("/api/settings/task-field-options/{$option->id}/archive", ['archived' => true])->assertOk();

        $this->assertSame([], TaskFieldOption::labels('status', TaskBoard::Tasks));
        $this->assertSame('Pronto', $task->fresh()->status);
        $this->assertSame($events, $task->events()->count());
        $this->postJson("/api/settings/task-field-options/{$option->id}/archive", ['archived' => false])->assertOk();
        $this->assertSame(['Pronto'], array_column(TaskFieldOption::labels('status', TaskBoard::Tasks), 'label'));
    }

    public function test_invalid_and_duplicate_options_are_rejected(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Settings)->create());
        $payload = ['field' => 'status', 'board' => null, 'label' => 'Pronto', 'color' => '#579bfc', 'position' => 0];
        $this->postJson('/api/settings/task-field-options', $payload)->assertCreated();
        $this->postJson('/api/settings/task-field-options', $payload)->assertUnprocessable()->assertJsonValidationErrors(['label' => 'Este rótulo já existe neste campo.']);
        $this->postJson('/api/settings/task-field-options', [...$payload, 'board' => 'tarefas'])->assertUnprocessable()->assertJsonValidationErrors(['label']);
        $this->postJson('/api/settings/task-field-options', [...$payload, 'field' => 'senha', 'color' => 'red'])->assertUnprocessable()->assertJsonValidationErrors(['field', 'color']);
    }

    public function test_field_options_load_the_active_global_labels_with_one_query(): void
    {
        $viewer = User::factory()->withScreens(Screen::RawData)->create();
        TaskFieldOption::query()->delete();
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => 'Segundo', 'position' => 2]);
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => 'Primeiro', 'position' => 1]);
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => 'tarefas', 'label' => 'Antigo de Tarefas']);
        TaskFieldOption::factory()->create(['field' => 'type', 'board' => null, 'label' => 'Arquivado', 'archived_at' => now()]);
        TaskFieldOption::factory()->create(['field' => 'type', 'board' => 'funil', 'label' => 'Antigo do Funil']);
        TaskFieldOption::factory()->create(['field' => 'type', 'board' => null, 'label' => 'Geral ativo']);

        DB::enableQueryLog();
        try {
            $this->actingAs($viewer)->getJson('/api/task-field-options?board=tarefas')->assertOk()
                ->assertJsonPath('fields.status.0.label', 'Primeiro')
                ->assertJsonPath('fields.status.1.label', 'Segundo')
                ->assertJsonCount(2, 'fields.status')
                ->assertJsonPath('fields.type.0.label', 'Geral ativo')
                ->assertJsonCount(1, 'fields.type')
                ->assertJsonPath('fields.priority', []);

            $queries = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'task_field_options'));
            $this->assertCount(1, $queries);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_planned_field_offers_the_monday_labels_and_existing_values_are_normalized(): void
    {
        TaskFieldOption::query()->where('field', 'planned')->delete();
        $variant = Task::factory()->create(['planned' => 'Planejado']);
        $unplanned = Task::factory()->create(['planned' => 'nao planejada']);
        $empty = Task::factory()->create(['planned' => null]);
        $events = $variant->events()->count();
        $migration = require database_path('migrations/2026_12_04_150000_seed_planned_field_options.php');

        $migration->up();
        $migration->up();
        (require database_path('migrations/2026_12_15_140000_make_task_field_options_global.php'))->up();

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())
            ->getJson('/api/task-field-options?board=tarefas')->assertOk()
            ->assertJsonPath('fields.planned.*.label', ['Planejada', 'Não Planejado']);
        $this->assertSame(['Planejada', 'Não Planejado', null], [$variant->fresh()->planned, $unplanned->fresh()->planned, $empty->fresh()->planned]);
        $this->assertSame($events, $variant->events()->count());
    }

    public function test_option_management_requires_settings_screen(): void
    {
        $this->getJson('/api/settings/task-field-options')->assertUnauthorized();
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create())->getJson('/api/settings/task-field-options')->assertForbidden();
    }
}
