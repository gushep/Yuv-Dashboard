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

        $this->assertCount(count(DefaultBoardAutomations::rules()), $rules);
        foreach (TaskBoard::cases() as $board) {
            $this->assertTrue($rules->contains(fn (BoardAutomation $rule): bool => $rule->board === $board && $rule->name === 'Data de início ao entrar em andamento' && $rule->enabled));
            $this->assertTrue($rules->contains(fn (BoardAutomation $rule): bool => $rule->board === $board && $rule->name === 'Data de conclusão ao implementar' && $rule->enabled));
        }
        $this->assertSame(['Validado'], $rules->firstWhere('name', 'Demanda validada vira item do Backlog')->trigger['to']);
        $this->assertFalse($rules->firstWhere('name', 'Demanda validada vira item do Backlog')->enabled);
        $this->assertFalse($rules->firstWhere('name', 'Modelo de descrição na task nova')->enabled);
    }

    public function test_turning_off_the_imported_start_date_rule_stops_filling_the_date(): void
    {
        BoardAutomation::query()->where('board', 'tarefas')->where('name', 'Data de início ao entrar em andamento')->update(['enabled' => false]);
        $task = Task::factory()->create(['status' => 'Backlog']);

        $task->update(['status' => 'Em progresso']);

        $this->assertNull($task->fresh()->starts_on);
    }

    public function test_imported_date_rules_also_work_on_the_backlog_board(): void
    {
        $task = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Backlog']);

        $task->update(['status' => 'Em andamento']);

        $this->assertSame('2026-12-03', $task->fresh()->starts_on->toDateString());
    }

    public function test_status_rule_from_monday_records_the_person_change_and_then_the_automation_change(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->create(['status' => 'QA - Testes']);

        $this->actingAs($user);
        app(TaskService::class)->update($task, ['status' => 'QA - Aprovado'], $user);

        $this->assertSame('CR - Aguardando', $task->fresh()->status);
        $events = $task->events()->where('field', 'status')->get();
        $this->assertSame([['QA - Testes', 'QA - Aprovado', 'metrics'], ['QA - Aprovado', 'CR - Aguardando', 'automation']],
            $events->map(fn ($event): array => [$event->from_value, $event->to_value, $event->source])->all());
        $this->assertSame($user->id, $events[1]->user_id);
    }

    public function test_status_rule_fills_another_field_in_the_same_save(): void
    {
        $task = Task::factory()->create(['status' => 'QA - Testes', 'rework' => false]);

        $task->update(['status' => 'QA - Reprovado']);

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

    public function test_moving_to_the_board_triggers_the_destination_rules(): void
    {
        BoardAutomation::factory()->inBoard(TaskBoard::Backlog)->triggeredBy(['type' => 'moved_to_board'])
            ->doing([['type' => 'set_field', 'field' => 'priority', 'value' => 'Alta'], ['type' => 'clear_field', 'field' => 'planned']])->create();
        $task = Task::factory()->create(['priority' => 'Baixa']);

        app(TaskService::class)->move($task, TaskBoard::Backlog);

        $this->assertSame(['Alta', null], [$task->fresh()->priority, $task->fresh()->planned]);
    }

    public function test_assigning_a_person_triggers_rules_that_chain_into_the_imported_date_rule(): void
    {
        $dev = User::factory()->create();
        BoardAutomation::factory()->triggeredBy(['type' => 'assignee_added', 'user_id' => $dev->id])
            ->doing([['type' => 'set_field', 'field' => 'status', 'value' => 'Em progresso']])->create();
        $task = Task::factory()->create(['status' => 'Backlog']);

        $task->syncAssignees([User::factory()->create()->id]);
        $this->assertSame('Backlog', $task->fresh()->status);

        $task->syncAssignees([$dev->id]);
        $task->refresh();

        $this->assertSame(['Em progresso', '2026-12-03'], [$task->status, $task->starts_on->toDateString()]);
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

    public function test_actions_move_and_derive_tasks_and_remove_everyone(): void
    {
        $creator = User::factory()->create();
        BoardAutomation::factory()->inBoard(TaskBoard::Funnel)->triggeredBy(['type' => 'status_changed', 'to' => ['Validado'], 'on_create' => false])
            ->doing([['type' => 'derive', 'board' => 'backlog', 'status' => null], ['type' => 'unassign', 'users' => [], 'actor' => false, 'all' => true]])
            ->create(['created_by' => $creator->id]);
        BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['Descontinuado'], 'on_create' => false])
            ->doing([['type' => 'move_board', 'board' => 'backlog', 'status' => 'Backlog']])->create();
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create(['status' => 'Novo', 'name' => 'Exportar relatório']);
        $demand->assignees()->sync([$creator->id]);
        $task = Task::factory()->create(['status' => 'Em progresso']);

        $demand->update(['status' => 'Validado']);
        $task->update(['status' => 'Descontinuado']);

        $derived = $demand->derived()->sole();
        $this->assertSame([TaskBoard::Backlog, 'Exportar relatório', $creator->id], [$derived->board, $derived->name, $derived->created_by]);
        $this->assertSame([], $demand->assignees()->pluck('users.id')->all());
        $this->assertSame([TaskBoard::Backlog, 'Backlog'], [$task->fresh()->board, $task->fresh()->status]);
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
        BoardAutomation::factory()->inBoard(TaskBoard::Tasks)->triggeredBy(['type' => 'task_created'])
            ->doing([['type' => 'derive', 'board' => 'backlog', 'status' => null]])->create(['created_by' => $creator->id]);
        $backlogRule = BoardAutomation::factory()->inBoard(TaskBoard::Backlog)->triggeredBy(['type' => 'task_created'])
            ->doing([['type' => 'derive', 'board' => 'tarefas', 'status' => null]])->create(['created_by' => $creator->id]);

        Task::factory()->create();

        $this->assertSame(1 + BoardAutomationEngine::MAX_DEPTH, Task::query()->count());
        $this->assertTrue(TaskAutomationRun::query()->where('status', TaskAutomationRun::ERROR)->where('message', 'like', 'Limite de%')->exists());
        $this->assertGreaterThan(0, $backlogRule->fresh()->runs_count);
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
        $task = Task::factory()->create(['status' => 'QA - Testes', 'rework' => false]);

        MondayMirror::withoutMirroring(fn () => $task->update(['status' => 'QA - Aprovado']));
        MondayMirror::withoutMirroring(fn () => $task->update(['status' => 'QA - Reprovado']));

        $this->assertSame('QA - Reprovado', $task->fresh()->status);
        $this->assertTrue($task->fresh()->rework);
        $this->assertSame(0, TaskAutomationRun::query()->count());
    }

    public function test_disabled_rules_and_rules_from_other_boards_do_not_run(): void
    {
        BoardAutomation::factory()->triggeredBy(['type' => 'task_created'])->doing([['type' => 'set_field', 'field' => 'priority', 'value' => 'Alta']])->create(['enabled' => false]);
        BoardAutomation::factory()->inBoard(TaskBoard::Backlog)->triggeredBy(['type' => 'task_created'])->doing([['type' => 'set_field', 'field' => 'priority', 'value' => 'Alta']])->create();

        $task = Task::factory()->create(['priority' => 'Baixa']);

        $this->assertSame('Baixa', $task->fresh()->priority);
    }
}
