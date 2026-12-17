<?php

namespace Tests\Feature;

use App\Models\BoardAutomation;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskAutomationRun;
use App\Models\User;
use App\Notifications\TaskActivityNotification;
use App\Services\BoardAutomationEngine;
use App\Services\MondayMirror;
use App\Services\TaskChecklistService;
use App\Services\TaskCommentService;
use App\Services\TaskService;
use App\Support\DefaultBoardAutomations;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class BoardAutomationEngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-03 15:00:00');
    }

    public function test_migration_imports_the_fixed_rules_and_the_monday_automations_as_editable_rules(): void
    {
        $rules = BoardAutomation::query()->orderBy('board')->orderBy('position')->get();

        // Quadro único: as cópias das duas regras de data no Funil e no Backlog são apagadas e só a de Tarefas fica.
        $this->assertCount(count(DefaultBoardAutomations::rules()) - 4, $rules);
        foreach (['Data de início ao entrar em andamento', 'Data de conclusão ao implementar'] as $name) {
            $this->assertSame(['tarefas' => true], $rules->where('name', $name)->mapWithKeys(fn (BoardAutomation $rule): array => [$rule->board->value => $rule->enabled])->all());
        }
        $this->assertFalse($rules->firstWhere('name', 'Modelo de descrição na task nova')->enabled);
    }

    public function test_turning_off_the_imported_start_date_rule_stops_filling_the_date(): void
    {
        BoardAutomation::query()->where('board', 'tarefas')->where('name', 'Data de início ao entrar em andamento')->update(['enabled' => false]);
        $task = Task::factory()->create(['status' => 'Backlog']);

        $task->update(['status' => 'Em andamento']);

        $this->assertNull($task->fresh()->starts_on);
    }

    public function test_imported_date_rules_also_work_on_tasks_in_the_backlog_stage(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Backlog']);

        $task->update(['status' => 'Em andamento']);

        $this->assertSame('2026-12-03', $task->fresh()->starts_on->toDateString());
    }

    public function test_status_rule_from_monday_records_the_person_change_and_then_the_automation_change(): void
    {
        $user = User::factory()->create();
        BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['Em QA'], 'on_create' => false])
            ->doing([['type' => 'set_field', 'field' => 'status', 'value' => 'Concluído']])->create();
        $task = Task::factory()->create(['status' => 'Em andamento']);

        $this->actingAs($user);
        app(TaskService::class)->update($task, ['status' => 'Em QA'], $user);

        $this->assertSame('Concluído', $task->fresh()->status);
        $events = $task->events()->where('field', 'status')->get();
        $this->assertSame([['Em andamento', 'Em QA', 'metrics'], ['Em QA', 'Concluído', 'automation']],
            $events->map(fn ($event): array => [$event->from_value, $event->to_value, $event->source])->all());
        $this->assertSame($user->id, $events[1]->user_id);
    }

    public function test_status_rule_fills_another_field_in_the_same_save(): void
    {
        $task = Task::factory()->create(['status' => 'Em QA', 'rework' => false]);

        $task->update(['status' => 'Em andamento']);

        $this->assertTrue($task->fresh()->rework);
        $this->assertSame('automation', $task->events()->where('field', 'rework')->sole()->source);
        $rule = BoardAutomation::query()->where('name', 'QA reprovado marca Retrabalho')->sole();
        $this->assertSame(1, $rule->runs_count);
        $this->assertSame(TaskAutomationRun::OK, $rule->runs()->sole()->status);
    }

    public function test_field_changed_trigger_respects_the_from_and_to_values(): void
    {
        BoardAutomation::factory()->triggeredBy(['type' => 'field_changed', 'field' => 'priority', 'from' => 'Baixa', 'to' => 'Alta'])
            ->doing([['type' => 'set_field', 'field' => 'impediment', 'value' => 'Revisar escopo']])->create();
        $fromMedium = Task::factory()->create(['priority' => 'Média']);
        $fromLow = Task::factory()->create(['priority' => 'Baixa']);

        $fromMedium->update(['priority' => 'Alta']);
        $fromLow->update(['priority' => 'Alta']);

        $this->assertNull($fromMedium->fresh()->impediment);
        $this->assertSame('Revisar escopo', $fromLow->fresh()->impediment);
    }

    public function test_conditions_must_all_match(): void
    {
        BoardAutomation::factory()->triggeredBy(['type' => 'task_created'])
            ->state(['conditions' => [['field' => 'type', 'operator' => 'equals', 'value' => 'bug'], ['field' => 'client', 'operator' => 'contains', 'value' => 'acme']]])
            ->doing([['type' => 'set_field', 'field' => 'production_bug', 'value' => true]])->create();

        $bug = Task::factory()->create(['type' => 'Bug', 'client' => 'ACME Brasil']);
        $otherClient = Task::factory()->create(['type' => 'Bug', 'client' => 'Outro']);

        $this->assertTrue($bug->fresh()->production_bug);
        $this->assertFalse($otherClient->fresh()->production_bug);
    }

    public function test_assigning_a_person_triggers_rules_that_chain_into_the_imported_date_rule(): void
    {
        $dev = User::factory()->create();
        BoardAutomation::factory()->triggeredBy(['type' => 'assignee_added', 'user_id' => $dev->id])
            ->doing([['type' => 'set_field', 'field' => 'status', 'value' => 'Em andamento']])->create();
        $task = Task::factory()->create(['status' => 'Backlog']);

        $task->syncAssignees([User::factory()->create()->id]);
        $this->assertSame('Backlog', $task->fresh()->status);

        $task->syncAssignees([$dev->id]);
        $task->refresh();

        $this->assertSame(['Em andamento', '2026-12-03'], [$task->status, $task->starts_on->toDateString()]);
        $this->assertSame(['automation', 'automation'], [
            $task->events()->where('field', 'status')->sole()->source,
            $task->events()->where('field', 'starts_on')->sole()->source,
        ]);
    }

    public function test_new_comment_notifies_the_assignees_in_the_bell(): void
    {
        Notification::fake();
        $assignee = User::factory()->create();
        $author = User::factory()->create();
        BoardAutomation::factory()->triggeredBy(['type' => 'comment_created'])
            ->doing([['type' => 'notify', 'users' => [], 'assignees' => true, 'actor' => false, 'message' => 'Comentário novo para conferir.']])->create(['name' => 'Avisar comentário']);
        $task = Task::factory()->create();
        $task->assignees()->sync([$assignee->id]);

        app(TaskCommentService::class)->create($task, $author, 'Pode revisar?');

        Notification::assertSentTo($assignee, TaskActivityNotification::class, fn (TaskActivityNotification $notification): bool => $notification->change['kind'] === 'automation'
            && $notification->change['text'] === 'Comentário novo para conferir.' && $notification->change['task_id'] === $task->id);
    }

    public function test_completing_the_checklist_triggers_the_rule_only_when_every_item_is_done(): void
    {
        $user = User::factory()->create();
        BoardAutomation::factory()->triggeredBy(['type' => 'checklist_completed'])
            ->doing([['type' => 'set_field', 'field' => 'status', 'value' => 'QA - Testes']])->create();
        $task = Task::factory()->create(['status' => 'Em progresso', 'starts_on' => '2026-12-01']);
        $checklist = app(TaskChecklistService::class);
        $first = $checklist->add($task, 'Implementar');
        $second = $checklist->add($task, 'Testar');

        $checklist->toggle($task, $first, true, $user);
        $this->assertSame('Em progresso', $task->fresh()->status);

        $checklist->toggle($task, $second, true, $user);
        $this->assertSame('QA - Testes', $task->fresh()->status);
    }

    public function test_daily_command_runs_date_rules_once_per_task_and_day(): void
    {
        $rule = BoardAutomation::factory()->triggeredBy(['type' => 'date_arrives', 'field' => 'starts_on'])
            ->doing([['type' => 'set_field', 'field' => 'priority', 'value' => 'Alta']])->create();
        $today = Task::factory()->createQuietly(['starts_on' => '2026-12-03', 'priority' => 'Baixa']);
        $tomorrow = Task::factory()->createQuietly(['starts_on' => '2026-12-04', 'priority' => 'Baixa']);

        $this->artisan('metrics:board-automations-daily')->assertSuccessful();
        $this->artisan('metrics:board-automations-daily')->assertSuccessful();

        $this->assertSame(['Alta', 'Baixa'], [$today->fresh()->priority, $tomorrow->fresh()->priority]);
        $this->assertSame(1, $rule->runs()->count());
    }

    public function test_actions_assign_the_actor_add_the_current_sprint_and_comment(): void
    {
        $actor = User::factory()->create();
        $creator = User::factory()->create();
        $sprint = Sprint::factory()->create(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-12']);
        BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['Pronto para começar'], 'on_create' => false])
            ->doing([
                ['type' => 'assign', 'users' => [], 'actor' => true],
                ['type' => 'add_current_sprint'],
                ['type' => 'comment', 'text' => 'Entrou na sprint.'],
            ])->create(['created_by' => $creator->id]);
        $task = Task::factory()->create(['status' => 'Backlog']);

        $this->actingAs($actor);
        $task->update(['status' => 'Pronto para começar']);

        $this->assertSame([$actor->id], $task->assignees()->pluck('users.id')->all());
        $this->assertSame([$sprint->id], $task->sprints()->pluck('sprints.id')->all());
        $comment = $task->comments()->sole();
        $this->assertSame([$actor->id, 'Entrou na sprint.'], [$comment->user_id, $comment->body]);
        $this->assertSame('automation', $task->events()->where('field', 'assignees')->sole()->source);
    }

    public function test_rules_saved_in_another_board_apply_to_tasks_in_any_stage(): void
    {
        $creator = User::factory()->create();
        BoardAutomation::factory()->inBoard(TaskBoard::Funnel)->triggeredBy(['type' => 'status_changed', 'to' => ['Validado'], 'on_create' => false])
            ->doing([['type' => 'unassign', 'users' => [], 'actor' => false, 'all' => true]])
            ->create(['created_by' => $creator->id]);
        $task = Task::factory()->create(['status' => 'Novo']);
        $task->assignees()->sync([$creator->id]);

        $task->update(['status' => 'Validado']);

        $this->assertSame([], $task->assignees()->pluck('users.id')->all());
        $this->assertSame(1, Task::query()->count());
    }

    public function test_rules_that_trigger_each_other_run_once_per_chain(): void
    {
        $toB = BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['Parado'], 'on_create' => false])
            ->doing([['type' => 'set_field', 'field' => 'status', 'value' => 'Bloqueado']])->create(['position' => 1]);
        $toA = BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['Bloqueado'], 'on_create' => false])
            ->doing([['type' => 'set_field', 'field' => 'status', 'value' => 'Parado']])->create(['position' => 2]);
        $task = Task::factory()->create(['status' => 'Em progresso']);

        $task->update(['status' => 'Parado']);

        $this->assertSame('Parado', $task->fresh()->status);
        $this->assertSame([1, 1], [$toB->fresh()->runs_count, $toA->fresh()->runs_count]);
        $this->assertSame(['Parado', 'Bloqueado', 'Parado'], $task->events()->where('field', 'status')->pluck('to_value')->all());
    }

    public function test_chained_actions_stop_at_the_depth_limit_and_log_the_error(): void
    {
        $creator = User::factory()->create();
        $rules = collect(range(1, BoardAutomationEngine::MAX_DEPTH + 1))->map(fn (int $position): BoardAutomation => BoardAutomation::factory()
            ->triggeredBy(['type' => 'comment_created'])->doing([['type' => 'comment', 'text' => "Regra {$position}"]])
            ->create(['created_by' => $creator->id, 'position' => $position]));
        $task = Task::factory()->create();

        app(TaskCommentService::class)->create($task, $creator, 'Começo');

        $this->assertSame(1 + BoardAutomationEngine::MAX_DEPTH, $task->comments()->count());
        $this->assertTrue(TaskAutomationRun::query()->where('status', TaskAutomationRun::ERROR)->where('message', 'like', 'Limite de%')->exists());
        $this->assertSame(TaskAutomationRun::ERROR, $rules->last()->runs()->sole()->status);
    }

    public function test_failing_action_is_logged_without_undoing_the_change(): void
    {
        $rule = BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['Pronto para começar'], 'on_create' => false])
            ->doing([['type' => 'add_current_sprint']])->create();
        $task = Task::factory()->create(['status' => 'Backlog']);

        $task->update(['status' => 'Pronto para começar']);

        $this->assertSame('Pronto para começar', $task->fresh()->status);
        $run = $rule->runs()->sole();
        $this->assertSame([TaskAutomationRun::ERROR, 'Nenhuma sprint em andamento para adicionar a task.', $task->id], [$run->status, $run->message, $run->task_id]);
    }

    public function test_changes_coming_from_monday_only_get_the_same_save_fields(): void
    {
        $task = Task::factory()->create(['status' => 'Em andamento', 'starts_on' => '2026-12-01', 'rework' => false]);

        MondayMirror::withoutMirroring(fn () => $task->update(['status' => 'Em QA']));
        MondayMirror::withoutMirroring(fn () => $task->update(['status' => 'Em andamento']));

        $this->assertSame('Em andamento', $task->fresh()->status);
        $this->assertTrue($task->fresh()->rework);
        $this->assertSame(0, TaskAutomationRun::query()->count());
    }

    public function test_disabled_rules_and_creation_rules_of_another_stage_do_not_run(): void
    {
        BoardAutomation::factory()->triggeredBy(['type' => 'task_created'])->doing([['type' => 'set_field', 'field' => 'priority', 'value' => 'Alta']])->create(['enabled' => false]);
        BoardAutomation::factory()->inBoard(TaskBoard::Backlog)->triggeredBy(['type' => 'task_created'])->doing([['type' => 'set_field', 'field' => 'priority', 'value' => 'Alta']])->create();

        $task = Task::factory()->create(['priority' => 'Baixa']);

        $this->assertSame('Baixa', $task->fresh()->priority);
    }
}
