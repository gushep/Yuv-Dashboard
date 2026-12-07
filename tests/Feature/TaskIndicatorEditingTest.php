<?php

namespace Tests\Feature;

use App\Mcp\Tools\TaskOptionsTool;
use App\Mcp\Tools\UpdateTaskTool;
use App\Models\Task;
use App\Models\User;
use App\Screen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TaskIndicatorEditingTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_creates_updates_lists_and_clears_indicator_fields_with_history(): void
    {
        Http::preventStrayRequests();
        $editor = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create();
        $this->actingAs($editor);
        $response = $this->postJson('/api/tasks', [
            'board' => 'tarefas', 'name' => 'Corrigir acesso', 'remaining_hours' => 5.5,
            'impediment' => 'Acesso pendente', 'module' => 'Rastreamento',
        ])->assertCreated()->assertJsonPath('task.remainingHours', 5.5)
            ->assertJsonPath('task.impediment', 'Acesso pendente')->assertJsonPath('task.module', 'Rastreamento');
        $id = $response->json('task.id');

        $this->patchJson("/api/tasks/{$id}", ['remaining_hours' => 0, 'impediment' => 'Aguardando QA', 'module' => 'Mapa'])
            ->assertOk()->assertJsonPath('task.remainingHours', 0);
        $this->getJson('/api/tasks')->assertOk()->assertJsonPath('tasks.0.remainingHours', 0)
            ->assertJsonPath('tasks.0.impediment', 'Aguardando QA')->assertJsonPath('tasks.0.module', 'Mapa');
        $this->assertDatabaseHas('task_events', ['task_id' => $id, 'user_id' => $editor->id, 'field' => 'remaining_hours', 'from_value' => 5.5, 'to_value' => 0]);
        $this->assertDatabaseHas('task_events', ['task_id' => $id, 'field' => 'impediment', 'to_value' => json_encode('Aguardando QA')]);
        $this->patchJson("/api/tasks/{$id}", ['remaining_hours' => null, 'impediment' => null, 'module' => null])
            ->assertOk()->assertJsonPath('task.remainingHours', null)->assertJsonPath('task.impediment', null)->assertJsonPath('task.module', null);
        $this->assertDatabaseHas('tasks', ['id' => $id, 'remaining_hours' => null, 'impediment' => null, 'module' => null]);
        Http::assertNothingSent();
    }

    /** @return array<string, array{string, mixed}> */
    public static function invalidFields(): array
    {
        return [
            'restante negativo' => ['remaining_hours', -1],
            'restante fora do limite' => ['remaining_hours', 1000000],
            'restante não numérico' => ['remaining_hours', 'muitas horas'],
            'impedimento longo' => ['impediment', str_repeat('x', 256)],
            'módulo longo' => ['module', str_repeat('x', 256)],
        ];
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_indicator_fields_are_rejected_without_changing_the_task(string $field, mixed $value): void
    {
        Http::preventStrayRequests();
        $task = Task::factory()->create(['remaining_hours' => 4, 'impediment' => 'Dependência externa', 'module' => 'Mapa']);
        $editor = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create();

        $this->actingAs($editor)->patchJson("/api/tasks/{$task->id}", [$field => $value])
            ->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'remaining_hours' => 4, 'impediment' => 'Dependência externa', 'module' => 'Mapa']);
        Http::assertNothingSent();
    }

    public function test_mcp_advertises_and_updates_the_same_indicator_fields_without_monday(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $task = Task::factory()->create();
        $editor = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create();

        IndicatorEditingServer::actingAs($editor)->tool(TaskOptionsTool::class, ['task_id' => $task->id])->assertOk()
            ->assertSee(['"id":"remaining_hours"', '"id":"impediment"', '"id":"module"']);
        IndicatorEditingServer::actingAs($editor)->tool(UpdateTaskTool::class, [
            'task_id' => $task->id, 'fields' => ['remaining_hours' => 2.5, 'impediment' => 'Infra', 'module' => 'Mapas'],
        ])->assertOk()->assertSee('"saved":true');

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'remaining_hours' => 2.5, 'impediment' => 'Infra', 'module' => 'Mapas']);
        $this->assertSame($editor->id, $task->events()->where('field', 'remaining_hours')->sole()->user_id);
        Http::assertNothingSent();
    }
}

class IndicatorEditingServer extends Server
{
    protected array $tools = [TaskOptionsTool::class, UpdateTaskTool::class];
}
