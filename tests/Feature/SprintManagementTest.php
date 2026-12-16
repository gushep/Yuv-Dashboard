<?php

namespace Tests\Feature;

use App\Models\Sprint;
use App\Models\Task;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SprintManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-02 12:00:00');
    }

    public function test_list_marks_the_open_sprint_that_contains_today_as_current_and_suggests_the_next_number(): void
    {
        Sprint::factory()->create(['number' => 20, 'starts_on' => '2026-11-16', 'ends_on' => '2026-11-27']);
        $closedToday = Sprint::factory()->create(['number' => 21, 'starts_on' => '2026-11-28', 'ends_on' => '2026-12-01', 'completed_at' => now()]);
        $current = Sprint::factory()->create(['number' => 22, 'starts_on' => '2026-12-02', 'ends_on' => '2026-12-11']);

        $response = $this->actingAs(User::factory()->withScreens(Screen::RawData)->create())->getJson(route('sprints.index'));

        $response->assertOk()->assertJsonPath('currentId', $current->id)->assertJsonPath('suggestedNumber', 23);
        $this->assertFalse(collect($response->json('sprints'))->firstWhere('id', $closedToday->id)['isCurrent']);
    }

    public function test_list_queries_for_the_current_sprint_only_once_when_none_is_current(): void
    {
        Sprint::factory()->create(['number' => 20, 'starts_on' => '2026-11-16', 'ends_on' => '2026-11-27']);
        Sprint::factory()->create(['number' => 22, 'starts_on' => '2026-12-07', 'ends_on' => '2026-12-18']);
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create());

        DB::enableQueryLog();
        try {
            $this->getJson(route('sprints.index'))->assertOk()
                ->assertJsonPath('currentId', null)
                ->assertJsonPath('sprints.0.isCurrent', false)
                ->assertJsonPath('sprints.1.isCurrent', false);

            $currentLookups = collect(DB::getQueryLog())->filter(fn (array $entry): bool => str_contains($entry['query'], 'starts_on') && str_contains($entry['query'], 'ends_on'));
            $this->assertCount(1, $currentLookups);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_creating_without_number_uses_the_next_in_sequence_and_a_default_name(): void
    {
        Sprint::factory()->create(['number' => 22, 'starts_on' => '2026-12-02', 'ends_on' => '2026-12-11']);

        $this->actingAs($this->editor())
            ->postJson(route('sprints.store'), ['starts_on' => '2026-12-14', 'ends_on' => '2026-12-23'])
            ->assertCreated()
            ->assertJsonPath('sprint.number', 23)
            ->assertJsonPath('sprint.name', 'Sprint 23');

        $this->assertDatabaseHas('sprints', ['number' => 23, 'name' => 'Sprint 23']);
    }

    public function test_dates_cannot_overlap_another_sprint(): void
    {
        Sprint::factory()->create(['number' => 22, 'starts_on' => '2026-12-02', 'ends_on' => '2026-12-11']);

        $this->actingAs($this->editor())
            ->postJson(route('sprints.store'), ['starts_on' => '2026-12-10', 'ends_on' => '2026-12-20'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('starts_on');

        $this->assertDatabaseCount('sprints', 1);
    }

    public function test_a_sprint_can_start_on_the_day_the_previous_one_ends(): void
    {
        Sprint::factory()->create(['number' => 22, 'starts_on' => '2026-12-02', 'ends_on' => '2026-12-11']);

        $this->actingAs($this->editor())
            ->postJson(route('sprints.store'), ['starts_on' => '2026-12-11', 'ends_on' => '2026-12-20'])
            ->assertCreated();

        $this->assertDatabaseCount('sprints', 2);
    }

    public function test_editing_a_sprint_does_not_conflict_with_its_own_period(): void
    {
        $sprint = Sprint::factory()->create(['number' => 22, 'starts_on' => '2026-12-02', 'ends_on' => '2026-12-11']);

        $this->actingAs($this->editor())
            ->putJson(route('sprints.update', $sprint), ['number' => 22, 'name' => 'Sprint 22 · Natal', 'starts_on' => '2026-12-02', 'ends_on' => '2026-12-12'])
            ->assertOk();

        $this->assertSame('2026-12-12', $sprint->fresh()->ends_on->toDateString());
    }

    public function test_writing_requires_the_update_cards_permission(): void
    {
        $sprint = Sprint::factory()->create();
        $this->actingAs(User::factory()->withScreens(Screen::RawData)->create());

        $this->postJson(route('sprints.store'), ['starts_on' => '2027-01-04', 'ends_on' => '2027-01-15'])->assertForbidden();
        $this->putJson(route('sprints.update', $sprint), ['starts_on' => '2027-01-04', 'ends_on' => '2027-01-15'])->assertForbidden();
        $this->postJson(route('sprints.complete', $sprint))->assertForbidden();
        $this->postJson(route('sprints.reopen', $sprint))->assertForbidden();

        $this->assertNull($sprint->fresh()->completed_at);
    }

    public function test_listing_requires_the_tasks_or_the_sprints_screen(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Epics)->create())->getJson(route('sprints.index'))->assertForbidden();
    }

    /** "Atualizar cards" depende da tela Tarefas: só com a tela Sprints a lista é somente leitura. */
    public function test_sprints_screen_alone_reads_the_list_but_cannot_manage(): void
    {
        $sprint = Sprint::factory()->create(['number' => 22, 'starts_on' => '2026-11-23', 'ends_on' => '2026-12-04']);

        $this->actingAs(User::factory()->withScreens(Screen::Sprints)->canUpdateItems()->create());
        $this->getJson(route('sprints.index'))->assertOk()->assertJsonPath('sprints.0.id', $sprint->id);
        $this->postJson(route('sprints.complete', $sprint))->assertForbidden();

        $this->assertNull($sprint->fresh()->completed_at);
    }

    public function test_sprints_screen_opens_on_the_list_and_the_numbered_address_keeps_the_indicators_with_a_way_back(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Sprints)->create());

        $this->get('/sprints')->assertOk()->assertSee('id="sprint-list"', false)->assertSee('sprint-list.js', false);
        $this->get('/sprints/22')->assertOk()->assertSee('id="sprint-kpis"', false)->assertSee('← Voltar para a lista');
    }

    public function test_completing_with_carry_over_moves_only_unfinished_tasks_to_the_next_sprint_and_records_history(): void
    {
        $sprint = Sprint::factory()->create(['number' => 22, 'starts_on' => '2026-11-23', 'ends_on' => '2026-12-04']);
        $next = Sprint::factory()->create(['number' => 23, 'starts_on' => '2026-12-07', 'ends_on' => '2026-12-18']);
        $inProgress = Task::factory()->create(['status' => 'Em progresso']);
        $implemented = Task::factory()->create(['status' => 'Implementado']);
        $cancelled = Task::factory()->create(['status' => 'Cancelado']);
        foreach ([$inProgress, $implemented, $cancelled] as $task) {
            $task->sprints()->attach($sprint);
        }
        $editor = $this->editor();

        $this->actingAs($editor)
            ->postJson(route('sprints.complete', $sprint), ['carry_over' => true])
            ->assertOk()
            ->assertJsonPath('carriedOver', 1)
            ->assertJsonPath('nextSprintId', $next->id);

        $this->assertNotNull($sprint->fresh()->completed_at);
        $this->assertEqualsCanonicalizing([$sprint->id, $next->id], $inProgress->sprints()->pluck('sprints.id')->all());
        $this->assertSame([$sprint->id], $implemented->sprints()->pluck('sprints.id')->all());
        $this->assertSame([$sprint->id], $cancelled->sprints()->pluck('sprints.id')->all());
        $event = $inProgress->events()->where('field', 'sprints')->sole();
        $this->assertSame([[$sprint->id], [$sprint->id, $next->id]], [$event->from_value, $event->to_value]);
        $this->assertSame($editor->id, $event->user_id);
    }

    public function test_carry_over_without_a_next_sprint_is_rejected_and_keeps_the_sprint_open(): void
    {
        $sprint = Sprint::factory()->create(['number' => 22]);

        $this->actingAs($this->editor())
            ->postJson(route('sprints.complete', $sprint), ['carry_over' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('carry_over');

        $this->assertNull($sprint->fresh()->completed_at);
    }

    public function test_completed_sprint_can_be_reopened(): void
    {
        $sprint = Sprint::factory()->create(['completed_at' => now()]);

        $this->actingAs($this->editor())->postJson(route('sprints.reopen', $sprint))->assertOk()->assertJsonPath('sprint.completedAt', null);

        $this->assertNull($sprint->fresh()->completed_at);
    }

    public function test_carry_over_without_edit_permission_returns_403_without_completing_or_moving_any_task(): void
    {
        $sprint = Sprint::factory()->create(['number' => 22]);
        $next = Sprint::factory()->create(['number' => 23]);
        $allowed = Task::factory()->inBoard(TaskBoard::Tasks)->create(['status' => 'Em progresso']);
        $denied = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Em progresso']);
        $allowed->sprints()->attach($sprint);
        $denied->sprints()->attach($sprint);

        $viewer = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->withTaskPermissions(['view'])->create();
        $this->actingAs($viewer)->postJson(route('sprints.complete', $sprint), ['carry_over' => true])->assertForbidden();

        $this->assertNull($sprint->fresh()->completed_at);
        $this->assertSame([$sprint->id], $allowed->sprints()->pluck('sprints.id')->all());
        $this->assertSame([$sprint->id], $denied->sprints()->pluck('sprints.id')->all());
        $this->assertDatabaseMissing('task_events', ['field' => 'sprints']);
    }

    public function test_carry_over_only_requires_edit_permission_for_tasks_that_will_be_carried(): void
    {
        $sprint = Sprint::factory()->create(['number' => 22]);
        $next = Sprint::factory()->create(['number' => 23]);
        $pending = Task::factory()->inBoard(TaskBoard::Tasks)->create(['status' => 'Em progresso']);
        $done = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Implementado']);
        $removed = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Cancelado']);
        $archived = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Em progresso', 'archived_at' => now()]);
        foreach ([$pending, $done, $removed, $archived] as $task) {
            $task->sprints()->attach($sprint);
        }

        $this->actingAs($this->boardEditor())->postJson(route('sprints.complete', $sprint), ['carry_over' => true])
            ->assertOk()->assertJsonPath('carriedOver', 1)->assertJsonPath('nextSprintId', $next->id);

        $this->assertNotNull($sprint->fresh()->completed_at);
        $this->assertSame([$sprint->id, $next->id], $pending->sprints()->orderBy('sprints.id')->pluck('sprints.id')->all());
        foreach ([$done, $removed, $archived] as $task) {
            $this->assertSame([$sprint->id], $task->sprints()->pluck('sprints.id')->all());
        }
        $this->assertSame(1, $pending->events()->where('field', 'sprints')->count());
    }

    public function test_completing_without_carry_over_preserves_tasks_even_without_board_edit_permission(): void
    {
        $sprint = Sprint::factory()->create(['number' => 22]);
        $task = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Em progresso']);
        $task->sprints()->attach($sprint);

        $this->actingAs($this->boardEditor())->postJson(route('sprints.complete', $sprint), ['carry_over' => false])
            ->assertOk()->assertJsonPath('carriedOver', 0)->assertJsonPath('nextSprintId', null);

        $this->assertNotNull($sprint->fresh()->completed_at);
        $this->assertSame([$sprint->id], $task->sprints()->pluck('sprints.id')->all());
        $this->assertDatabaseMissing('task_events', ['task_id' => $task->id, 'field' => 'sprints']);
    }

    private function boardEditor(): User
    {
        return User::factory()->withScreens(Screen::RawData)->canUpdateItems()
            ->withTaskPermissions(['view', 'edit'])->create();
    }

    public function test_sprints_screen_viewer_cannot_change_sprints(): void
    {
        $sprint = Sprint::factory()->create();
        $this->actingAs(User::factory()->withScreens(Screen::Sprints)->create());

        $this->postJson(route('sprints.store'), ['starts_on' => '2027-01-04', 'ends_on' => '2027-01-15'])->assertForbidden();
        $this->putJson(route('sprints.update', $sprint), ['name' => 'Alterada', 'starts_on' => '2027-01-04', 'ends_on' => '2027-01-15'])->assertForbidden();
        $this->postJson(route('sprints.complete', $sprint))->assertForbidden();
        $this->postJson(route('sprints.reopen', $sprint))->assertForbidden();

        $this->assertDatabaseCount('sprints', 1);
        $this->assertNull($sprint->fresh()->completed_at);
        $this->assertDatabaseHas('sprints', ['id' => $sprint->id, 'name' => $sprint->name]);
    }

    public function test_sprints_screen_editor_can_create_a_sprint_with_update_items_permission(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Sprints, Screen::RawData)->canUpdateItems()->create())
            ->postJson(route('sprints.store'), ['starts_on' => '2027-01-04', 'ends_on' => '2027-01-15'])
            ->assertCreated()->assertJsonPath('sprint.number', 1);

        $this->assertDatabaseHas('sprints', ['number' => 1, 'starts_on' => '2027-01-04 00:00:00', 'ends_on' => '2027-01-15 00:00:00']);
    }

    private function editor(): User
    {
        return User::factory()->withScreens(Screen::RawData)->canUpdateItems()->create();
    }
}
