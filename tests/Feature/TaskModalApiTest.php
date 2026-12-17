<?php

namespace Tests\Feature;

use App\Models\Epic;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskEvent;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Notifications\FormSubmissionNotification;
use App\PublicForm;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O que o modal das tasks próprias (ItemDetail.openTask) lê das APIs: permissões da pessoa na task, opções dos campos,
 * histórico paginado e o id da task nos avisos do sininho.
 */
class TaskModalApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_task_json_tells_what_an_editor_can_do(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create());
        $demand = Task::factory()->create(['board' => TaskBoard::Funnel, 'status' => 'Novo']);

        $this->getJson("/api/tasks/{$demand->id}")->assertOk()
            ->assertJsonPath('task.can', [
                'edit' => true, 'move' => true, 'archive' => true, 'delete' => true, 'comment' => true,
                'duplicate' => true, 'generate' => true, 'approve' => true, 'reject' => true, 'support' => true,
            ])
            ->assertJsonMissingPath('task.moveTargets');
        $this->getJson('/api/tasks?board=funil')->assertOk()->assertJsonPath('tasks.0.can.edit', true);
    }

    public function test_task_json_follows_the_task_permissions_of_the_viewer(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withTaskPermissions(['view', 'comment'])->create());
        $task = Task::factory()->create(['board' => TaskBoard::Tasks]);

        $this->getJson("/api/tasks/{$task->id}")->assertOk()
            ->assertJsonPath('task.can', [
                'edit' => false, 'move' => false, 'archive' => false, 'delete' => false, 'comment' => true,
                'duplicate' => false, 'generate' => false, 'approve' => false, 'reject' => false, 'support' => false,
            ]);
    }

    public function test_full_history_is_paginated_from_the_newest(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create());
        $task = Task::factory()->create();
        foreach (range(1, 34) as $index) {
            $task->recordEvent('client', null, "Cliente {$index}");
        }
        $total = $task->events()->count();

        $this->getJson("/api/tasks/{$task->id}")->assertOk()->assertJsonCount(20, 'task.history')->assertJsonPath('task.eventsCount', $total);
        $this->getJson("/api/tasks/{$task->id}/events")->assertOk()
            ->assertJsonCount(30, 'events')
            ->assertJsonPath('pagination', ['page' => 1, 'perPage' => 30, 'total' => $total, 'lastPage' => 2]);
        $this->getJson("/api/tasks/{$task->id}/events?page=2")->assertOk()
            ->assertJsonCount($total - 30, 'events')
            ->assertJsonPath('events.'.($total - 31).'.field', 'created');
    }

    /**
     * Contrato de UI da tela Tarefas (AGENTS.md): o feed Atividade vem do mais recente para o mais antigo, e o empate de
     * horário desempata pelo id, também decrescente.
     */
    public function test_history_is_newest_first_with_ties_broken_by_id_descending(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create());
        $task = Task::factory()->create();
        $task->events()->delete();
        $at = now()->subHour()->startOfSecond();
        $older = TaskEvent::factory()->for($task)->create(['to_value' => 'antigo', 'occurred_at' => $at->copy()->subMinute()]);
        TaskEvent::factory()->for($task)->create(['to_value' => 'primeiro', 'occurred_at' => $at]);
        TaskEvent::factory()->for($task)->create(['to_value' => 'segundo', 'occurred_at' => $at]);
        $expected = ['segundo', 'primeiro', $older->to_value];

        $this->assertSame($expected, array_column($this->getJson("/api/tasks/{$task->id}/events")->assertOk()->json('events'), 'to'));
        $this->assertSame($expected, array_column($this->getJson("/api/tasks/{$task->id}")->assertOk()->json('task.history'), 'to'));
    }

    public function test_history_shows_names_and_flow_steps_instead_of_internal_codes(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create(['name' => 'Ana']);
        $this->actingAs($user);
        $sprint = Sprint::factory()->create(['number' => 22, 'name' => 'Sprint 22']);
        $epic = Epic::factory()->create(['name' => 'Rastreio']);
        $item = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo']);
        $item->syncAssignees([$user->id], $user);
        $item->update(['epic_id' => $epic->id]);
        // Passo "planned" gravado antes de 16/12/2026, quando ainda existia o Planejar: o histórico continua legível.
        $item->recordEvent('flow', null, 'planned', $user);
        $item->update(['board' => TaskBoard::Tasks]);
        $item->syncSprints([$sprint->id], $user);
        $item->syncAssignees([], $user);
        $copyId = $this->postJson("/api/tasks/{$item->id}/duplicate")->assertCreated()->json('task.id');

        $events = collect($this->getJson("/api/tasks/{$item->id}/events")->assertOk()->json('events'))->groupBy('field');
        $this->assertSame([['vazio', 'Ana'], ['Ana', 'vazio']], $events['assignees']->reverse()->map(fn (array $event): array => [$event['fromText'], $event['toText']])->values()->all());
        $this->assertSame(['vazio', 'Rastreio'], [$events['epic_id'][0]['fromText'], $events['epic_id'][0]['toText']]);
        $this->assertSame('Planejada na Sprint 22', $events['flow'][0]['toText']);
        $this->getJson("/api/tasks/{$copyId}/events")->assertOk()->assertJsonFragment(['field' => 'duplicated', 'to' => $item->id]);
    }

    public function test_history_requires_seeing_the_task(): void
    {
        $task = Task::factory()->create(['board' => TaskBoard::Funnel]);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->withTaskPermissions([])->create());

        $this->getJson("/api/tasks/{$task->id}/events")->assertForbidden();
    }

    public function test_field_options_open_for_the_tasks_screen_without_the_boards_screen(): void
    {
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => 'Em andamento', 'color' => '#2563eb']);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create());

        $this->getJson('/api/task-field-options?board=tarefas')->assertOk()
            ->assertJsonPath('fields.status', [['label' => 'Em andamento', 'color' => '#2563eb']]);

        $this->actingAs(User::factory()->withScreens(Screen::Firefighter)->create());
        $this->getJson('/api/task-field-options?board=tarefas')->assertForbidden();
    }

    public function test_bell_feed_carries_the_task_id_of_own_tasks(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['board' => TaskBoard::Funnel]);
        $user->notify(new FormSubmissionNotification(PublicForm::Demand, $task));

        $this->actingAs($user)->getJson(route('notifications.feed'))->assertOk()
            ->assertJsonPath('items.0.taskId', $task->id)
            ->assertJsonPath('items.0.itemId', '');
    }
}
