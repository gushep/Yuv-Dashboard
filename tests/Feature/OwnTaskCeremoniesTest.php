<?php

namespace Tests\Feature;

use App\Models\DailyAction;
use App\Models\MondayConnection;
use App\Models\PlanningRound;
use App\Models\PlanningSession;
use App\Models\Retrospective;
use App\Models\Sprint;
use App\Models\SprintReview;
use App\Models\SprintReviewFeedback;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\User;
use App\PlanningStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OwnTaskCeremoniesTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_ceremony_screens_read_the_metrics_schedule_without_monday_credentials(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(15, 0));
        Sprint::factory()->create(['number' => 17, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-14']);
        $user = User::factory()->scrumMaster()->create();
        $this->actingAs($user);

        $this->getJson('/api/planning')->assertOk()->assertJsonPath('sprintOptions.0.number', 17);
        $this->getJson('/api/daily?sprint=17')->assertOk()->assertJsonPath('sprint', 17);
        $this->getJson('/api/review')->assertOk()->assertJsonPath('sprints.0.number', 17);
        $this->getJson('/api/retro')->assertOk();

        $this->assertNull(MondayConnection::current()->token);
        Http::assertNothingSent();
    }

    public function test_planning_estimates_and_comments_on_the_local_task_atomically(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(15, 0));
        Sprint::factory()->create(['number' => 17, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-14']);
        $master = User::factory()->scrumMaster()->canUpdateItems()->create();
        $estimator = User::factory()->estimator()->create();
        $task = Task::factory()->create(['estimate_hours' => 4, 'description' => '<p>Escopo da task.</p>']);
        $this->actingAs($master)->postJson('/api/planning/sessions', ['sprint' => 17])->assertOk();
        $session = PlanningSession::query()->sole();
        $this->postJson("/api/planning/sessions/{$session->id}/rounds", ['item' => (string) $task->id])->assertOk();
        $round = PlanningRound::query()->sole();
        $this->getJson("/api/planning/rounds/{$round->id}/scope")->assertOk()->assertJsonPath('html', '<p>Escopo da task.</p>');
        $this->postJson("/api/planning/rounds/{$round->id}/estimate")->assertOk();
        $this->actingAs($estimator)->postJson("/api/planning/rounds/{$round->id}/votes", ['hours' => 8])->assertOk();
        $this->actingAs($master)->postJson("/api/planning/rounds/{$round->id}/reveal")->assertOk();

        $this->postJson("/api/planning/rounds/{$round->id}/decision", ['source' => 'planning', 'note' => 'Escopo revisado.'])->assertOk();

        $this->assertSame('8.00', $task->fresh()->estimate_hours);
        $this->assertDatabaseHas('task_events', ['task_id' => $task->id, 'field' => 'estimate_hours', 'user_id' => $master->id]);
        $this->assertDatabaseHas('planning_rounds', ['id' => $round->id, 'status' => 'closed', 'final_estimate' => 8]);
        $this->assertStringContainsString('Escopo revisado.', $task->comments()->sole()->body);
        $this->assertSame($master->id, $task->comments()->sole()->user_id);
        Http::assertNothingSent();
    }

    public function test_daily_records_task_reference_and_publishes_each_notice_and_resolution_once(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(15, 0));
        $sprint = Sprint::factory()->create(['number' => 17, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-14']);
        $task = Task::factory()->create(['monday_item_id' => '99123']);
        $task->syncSprints([$sprint->id]);
        $user = User::factory()->canUpdateItems()->create();
        $this->actingAs($user)->postJson('/api/daily/actions', [
            'sprint' => 17, 'description' => 'Aguardar acesso.', 'task_id' => $task->id,
        ])->assertOk()->assertJsonPath('actions.0.item.taskId', $task->id)->assertJsonPath('actions.0.item.id', (string) $task->id);
        $action = DailyAction::query()->sole();
        $this->assertSame($task->id, $action->task_id);
        $this->assertSame('99123', $action->item_id);
        $this->assertSame(1, $task->comments()->count());
        $this->postJson("/api/daily/actions/{$action->id}/notice")->assertUnprocessable();

        $this->postJson("/api/daily/actions/{$action->id}/complete", ['resolution' => 'Acesso liberado.', 'publish' => true])->assertOk();
        $this->postJson("/api/daily/actions/{$action->id}/publish")->assertUnprocessable();

        $this->assertSame(2, $task->comments()->count());
        $this->assertSame('published', $action->fresh()->publish_status);
        $this->assertStringContainsString('Acesso liberado.', $task->comments()->reorder()->latest('id')->first()->body);
        Http::assertNothingSent();
    }

    public function test_review_creates_one_local_demand_and_checks_funnel_create_permission(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(15, 0));
        Sprint::factory()->create(['number' => 16, 'starts_on' => '2026-11-16', 'ends_on' => '2026-11-30', 'completed_at' => now()->subDay()]);
        $user = User::factory()->scrumMaster()->withBoardPermissions(['funil' => ['create']])->create();
        $this->actingAs($user)->postJson('/api/review/reviews', ['sprint' => 16])->assertOk();
        $review = SprintReview::query()->sole();
        $this->postJson("/api/review/reviews/{$review->id}/feedbacks", ['type' => 'improvement', 'text' => 'Filtrar as entregas por filial.'])->assertOk();
        $feedback = SprintReviewFeedback::query()->sole();

        $this->postJson("/api/review/feedbacks/{$feedback->id}/demand")->assertOk();
        $this->postJson("/api/review/feedbacks/{$feedback->id}/demand")->assertUnprocessable();

        $demand = Task::query()->sole();
        $this->assertSame('funil', $demand->board->value);
        $this->assertSame('Novo', $demand->status);
        $this->assertStringContainsString('Filtrar as entregas por filial.', $demand->description);
        $this->assertSame((string) $demand->id, $feedback->fresh()->demand_item_id);
        $this->assertSame('/tarefas?task='.$demand->id, $feedback->fresh()->demand_url);
        $this->assertSame($user->id, $demand->created_by);
        Http::assertNothingSent();
    }

    public function test_forbidden_funnel_creation_leaves_feedback_and_tasks_unchanged(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(15, 0));
        Sprint::factory()->create(['number' => 16, 'starts_on' => '2026-11-16', 'ends_on' => '2026-11-30', 'completed_at' => now()->subDay()]);
        $user = User::factory()->scrumMaster()->canUpdateItems()->withBoardPermissions(['funil' => ['view']])->create();
        $this->actingAs($user)->postJson('/api/review/reviews', ['sprint' => 16])->assertOk();
        $review = SprintReview::query()->sole();
        $this->postJson("/api/review/reviews/{$review->id}/feedbacks", ['type' => 'idea', 'text' => 'Melhorar a busca.'])->assertOk();
        $feedback = SprintReviewFeedback::query()->sole();

        $this->postJson("/api/review/feedbacks/{$feedback->id}/demand")->assertForbidden();

        $this->assertDatabaseCount('tasks', 0);
        $this->assertNull($feedback->fresh()->demand_status);
        Http::assertNothingSent();
    }

    public function test_daily_comment_permission_can_be_granted_without_global_update_and_revoked_before_completion(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(15, 0));
        $sprint = Sprint::factory()->create(['number' => 17, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-14']);
        $task = Task::factory()->create();
        $task->syncSprints([$sprint->id]);
        $user = User::factory()->withBoardPermissions(['tarefas' => ['comment']])->create();
        $this->actingAs($user)->postJson('/api/daily/actions', ['sprint' => 17, 'description' => 'Acesso.', 'task_id' => $task->id])->assertOk();
        $action = DailyAction::query()->sole();
        $this->assertSame(1, $task->comments()->count());
        $user->update(['board_permissions' => ['tarefas' => ['view']]]);

        $this->postJson("/api/daily/actions/{$action->id}/complete", ['resolution' => 'Resolvido.', 'publish' => true])->assertForbidden();

        $this->assertSame('pending', $action->fresh()->status);
        $this->assertSame(1, $task->comments()->count());
        $this->postJson("/api/daily/actions/{$action->id}/complete", ['resolution' => 'Resolvido.', 'publish' => false])->assertOk();
        $this->assertSame('done', $action->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_daily_minutes_read_comments_from_own_tasks_and_skip_deleted_comments(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(15, 0));
        $sprint = Sprint::factory()->create(['number' => 17, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-14']);
        $task = Task::factory()->create();
        $task->syncSprints([$sprint->id]);
        $user = User::factory()->create(['name' => 'Ana']);
        TaskComment::factory()->for($task)->for($user)->create(['body' => 'Filtro revisado.', 'created_at' => now()->subHour()]);
        $deleted = TaskComment::factory()->for($task)->for($user)->create(['body' => 'Comentário excluído.', 'created_at' => now()->subHour()]);
        $deleted->delete();

        $this->actingAs($user)->getJson('/api/daily/minutes?sprint=17&date=2026-12-02')
            ->assertOk()->assertJsonPath('commentsAvailable', true)->assertJsonCount(1, 'cards.0.comments')
            ->assertJsonPath('cards.0.comments.0.text', 'Filtro revisado.')->assertJsonPath('cards.0.comments.0.author', 'Ana');

        Http::assertNothingSent();
    }

    public function test_planning_write_denial_keeps_estimate_and_revealed_round_unchanged(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(15, 0));
        Sprint::factory()->create(['number' => 17, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-14']);
        $user = User::factory()->scrumMaster()->withBoardPermissions(['tarefas' => ['view']])->create();
        $task = Task::factory()->create(['estimate_hours' => 4]);
        $this->actingAs($user)->postJson('/api/planning/sessions', ['sprint' => 17])->assertOk();
        $session = PlanningSession::query()->sole();
        $this->postJson("/api/planning/sessions/{$session->id}/rounds", ['item' => (string) $task->id])->assertOk();
        $round = PlanningRound::query()->sole();
        $round->update(['status' => PlanningStatus::Revealed, 'average' => 8]);

        $this->postJson("/api/planning/rounds/{$round->id}/decision", ['source' => 'planning'])->assertForbidden();

        $this->assertSame('4.00', $task->fresh()->estimate_hours);
        $this->assertSame(PlanningStatus::Revealed, $round->fresh()->status);
        $this->assertSame(0, $task->comments()->count());
        Http::assertNothingSent();
    }

    public function test_retrospective_links_to_own_tasks_and_keeps_completed_sprint_data(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(15, 0));
        $sprint = Sprint::factory()->create(['number' => 16, 'starts_on' => '2026-11-16', 'ends_on' => '2026-11-30', 'completed_at' => now()->subDay()]);
        $task = Task::factory()->create(['status' => 'Implementado']);
        $task->syncSprints([$sprint->id]);
        $user = User::factory()->scrumMaster()->canUpdateItems()->create();
        $this->actingAs($user)->postJson('/api/retro/retros', ['sprint' => 16])->assertOk();
        $retro = Retrospective::query()->sole();

        $this->postJson("/api/retro/retros/{$retro->id}/actions", ['description' => 'Revisar filtros.', 'item_id' => (string) $task->id])->assertOk();

        $this->assertDatabaseHas('retrospective_actions', ['retrospective_id' => $retro->id, 'item_id' => (string) $task->id, 'item_url' => '/tarefas?task='.$task->id]);
        Http::assertNothingSent();
    }

    public function test_reestimating_an_imported_task_replaces_the_old_monday_round_without_id_collisions(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(15, 0));
        Sprint::factory()->create(['number' => 17, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-14']);
        $task = Task::factory()->create(['estimate_hours' => 10, 'monday_item_id' => '888000']);
        $task->syncSprints([Sprint::query()->sole()->id]);
        $master = User::factory()->scrumMaster()->canUpdateItems()->create();
        $this->actingAs($master)->postJson('/api/planning/sessions', ['sprint' => 17])->assertOk();
        $session = PlanningSession::query()->sole();
        $previous = PlanningRound::factory()->create(['planning_session_id' => $session->id, 'item_id' => '888000',
            'item_url' => 'https://monday.com/boards/123/pulses/888000', 'status' => PlanningStatus::Closed,
            'ai_estimate' => 4, 'final_estimate' => 10, 'final_source' => 'planning', 'closed_at' => now()->subHour()]);
        $this->postJson("/api/planning/sessions/{$session->id}/rounds", ['item' => (string) $task->id])->assertOk();
        $current = PlanningRound::query()->latest('id')->first();
        $this->assertSame(4.0, $current->ai_estimate);
        $current->update(['status' => PlanningStatus::Revealed]);

        $this->postJson("/api/planning/rounds/{$current->id}/decision", ['source' => 'ai'])->assertOk();

        $this->assertSame(PlanningStatus::Canceled, $previous->fresh()->status);
        $this->assertSame('4.00', $task->fresh()->estimate_hours);
        Http::assertNothingSent();
    }

    public function test_archived_tasks_cannot_enter_planning_or_daily_and_their_links_are_not_rebound_to_another_id(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(15, 0));
        Sprint::factory()->create(['number' => 17, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-14']);
        $task = Task::factory()->create(['archived_at' => now()]);
        $master = User::factory()->scrumMaster()->canUpdateItems()->create();
        $this->actingAs($master)->postJson('/api/planning/sessions', ['sprint' => 17])->assertOk();
        $session = PlanningSession::query()->sole();

        $this->postJson("/api/planning/sessions/{$session->id}/rounds", ['item' => (string) $task->id])->assertUnprocessable();
        $this->postJson('/api/daily/actions', ['sprint' => 17, 'description' => 'Pendência.', 'task_id' => $task->id])->assertUnprocessable();

        $this->assertDatabaseCount('planning_rounds', 0);
        $this->assertDatabaseCount('daily_actions', 0);
        $this->assertDatabaseCount('task_comments', 0);
        Http::assertNothingSent();
    }

    public function test_daily_legacy_reference_uses_monday_id_and_never_an_unrelated_local_id(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(now()->setDate(2026, 12, 2)->setTime(15, 0));
        Sprint::factory()->create(['number' => 17, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-14']);
        $unrelated = Task::factory()->create();
        $imported = Task::factory()->create(['monday_item_id' => (string) $unrelated->id]);
        $master = User::factory()->canUpdateItems()->create();
        $this->actingAs($master)->postJson('/api/daily/actions', ['sprint' => 17, 'description' => 'Pendência.'])->assertOk();
        $action = DailyAction::query()->sole();
        $action->update(['item_id' => (string) $unrelated->id, 'item_url' => 'https://monday.com/boards/123/pulses/'.$unrelated->id]);

        $this->postJson("/api/daily/actions/{$action->id}/notice")->assertOk();

        $this->assertSame(0, $unrelated->comments()->count());
        $this->assertSame(1, $imported->comments()->count());
        $this->assertSame($imported->id, $action->fresh()->task_id);
        Http::assertNothingSent();
    }
}
