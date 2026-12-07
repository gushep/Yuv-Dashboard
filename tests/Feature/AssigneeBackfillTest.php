<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use App\Screen;
use App\Services\AssigneeBackfill;
use App\Services\TaskService;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AssigneeBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_linking_an_account_to_monday_makes_it_assignee_of_its_imported_tasks_without_notices_or_mirror(): void
    {
        Notification::fake();
        Queue::fake();
        $julio = User::factory()->create(['name' => 'Julio']);
        $other = User::factory()->create();
        $task = $this->imported([['id' => '777', 'name' => 'Julio'], ['id' => '888', 'name' => 'Outra']]);
        $task->assignees()->attach($other);
        $similarId = $this->imported([['id' => '7777', 'name' => 'Pessoa parecida']]);
        $local = $this->imported([['id' => '777', 'name' => 'Julio']]);
        $local->recordEvent('assignees', [], [], $other);
        $this->actingAs($other);
        config(['metrics.mirror_to_monday' => true]);

        $julio->update(['monday_user_id' => '777']);

        $this->assertEqualsCanonicalizing([$julio->id, $other->id], $task->assignees()->pluck('users.id')->all());
        $this->assertSame([], $similarId->assignees()->pluck('users.id')->all());
        $this->assertSame([], $local->assignees()->pluck('users.id')->all());
        $this->assertDatabaseHas('task_events', ['task_id' => $task->id, 'field' => 'assignees', 'source' => 'import', 'user_id' => null]);
        $this->assertDatabaseCount('task_mirror_changes', 0);
        Notification::assertNothingSent();
    }

    public function test_an_account_created_already_linked_gets_its_tasks(): void
    {
        $task = $this->imported([['id' => '555', 'name' => 'Hugo']]);

        $hugo = User::factory()->create(['monday_user_id' => '555']);

        $this->assertSame([$hugo->id], $task->assignees()->pluck('users.id')->all());
    }

    public function test_the_command_simulates_then_links_and_is_idempotent(): void
    {
        $task = $this->imported([['id' => '321', 'name' => 'João']]);
        $joao = User::withoutEvents(fn (): User => User::factory()->create(['name' => 'João', 'monday_user_id' => '321']));

        $this->artisan('metrics:link-assignees', ['--dry-run' => true])
            ->expectsOutputToContain('Simulação: 1 task(s) ganhariam responsável')->assertSuccessful();
        $this->assertSame([], $task->assignees()->pluck('users.id')->all());

        $this->artisan('metrics:link-assignees')->expectsOutputToContain('1 task(s) ganharam responsável')->assertSuccessful();
        $this->assertSame([$joao->id], $task->assignees()->pluck('users.id')->all());

        $this->artisan('metrics:link-assignees')->expectsOutputToContain('Nenhuma task para acertar')->assertSuccessful();
        $this->assertSame(1, $task->events()->where('field', 'assignees')->count());
    }

    public function test_a_local_assignee_change_after_candidate_selection_wins_over_the_backfill(): void
    {
        Queue::fake();
        $task = $this->imported([['id' => '777', 'name' => 'Pessoa importada']]);
        $linked = User::withoutEvents(fn (): User => User::factory()->create(['monday_user_id' => '777']));
        $actor = User::factory()->create();
        $task->assignees()->attach($actor);
        $this->afterCandidateSelection(fn () => app(TaskService::class)->update($task, ['assignees' => []], $actor));

        $changed = app(AssigneeBackfill::class)->forUser($linked);

        $this->assertSame([], $changed);
        $this->assertSame([], $task->assignees()->pluck('users.id')->all());
        $event = $task->events()->where('field', 'assignees')->sole();
        $this->assertSame('metrics', $event->source);
        $this->assertSame([$actor->id], $event->from_value);
        $this->assertSame([], $event->to_value);
    }

    public function test_a_backfill_that_already_finished_after_candidate_selection_is_not_recorded_twice(): void
    {
        Queue::fake();
        $task = $this->imported([['id' => '777', 'name' => 'Pessoa importada']]);
        $linked = User::withoutEvents(fn (): User => User::factory()->create(['monday_user_id' => '777']));
        $backfill = app(AssigneeBackfill::class);
        $this->afterCandidateSelection(function () use ($backfill, $linked, $task): void {
            $this->assertSame([$task->id], $backfill->forUser($linked));
        });

        $changed = $backfill->forUser($linked);

        $this->assertSame([], $changed);
        $this->assertSame([$linked->id], $task->assignees()->pluck('users.id')->all());
        $event = $task->events()->where('field', 'assignees')->sole();
        $this->assertSame('import', $event->source);
        $this->assertSame([], $event->from_value);
        $this->assertSame([$linked->id], $event->to_value);
    }

    public function test_the_imported_people_are_rechecked_after_candidate_selection(): void
    {
        Queue::fake();
        $task = $this->imported([['id' => '777', 'name' => 'Pessoa importada']]);
        $linked = User::withoutEvents(fn (): User => User::factory()->create(['monday_user_id' => '777']));
        $this->afterCandidateSelection(fn () => $task->update(['monday_people' => [['id' => '888', 'name' => 'Outra pessoa']]]));

        $changed = app(AssigneeBackfill::class)->forUser($linked);

        $this->assertSame([], $changed);
        $this->assertSame([], $task->assignees()->pluck('users.id')->all());
        $this->assertSame(0, $task->events()->where('field', 'assignees')->count());
    }

    public function test_the_task_list_brings_the_monday_names_of_tasks_without_local_assignees(): void
    {
        $this->imported([['id' => '999', 'name' => 'Gustavo Zuckert']]);

        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())
            ->getJson('/api/tasks')->assertOk()
            ->assertJsonPath('tasks.0.assignees', [])
            ->assertJsonPath('tasks.0.historicalAssignees', ['Gustavo Zuckert']);
    }

    /**
     * Intercala uma escrita real depois que o SELECT de candidatos já foi executado, antes de o reparo prosseguir.
     * SQLite não aplica FOR UPDATE; este teste reproduz decisões obsoletas sem simular bloqueios do MySQL.
     */
    private function afterCandidateSelection(Closure $callback): void
    {
        $called = false;
        DB::listen(function (QueryExecuted $query) use (&$called, $callback): void {
            if (! $called && str_contains($query->sql, 'monday_people') && str_contains($query->sql, 'not exists')) {
                $called = true;
                $callback();
            }
        });
    }

    /**
     * @param  list<array{id: string, name: string}>  $people
     */
    private function imported(array $people): Task
    {
        return Task::factory()->create(['monday_item_id' => (string) fake()->unique()->numberBetween(100000, 999999), 'monday_people' => $people]);
    }
}
