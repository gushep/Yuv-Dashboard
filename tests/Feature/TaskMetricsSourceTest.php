<?php

namespace Tests\Feature;

use App\Metrics\Daily;
use App\Metrics\MetricsData;
use App\Metrics\SprintKpis;
use App\Models\Epic;
use App\Models\MondayConnection;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\User;
use App\Screen;
use App\Services\MondayService;
use App\Services\MondaySnapshotService;
use App\Services\SprintTimeline;
use App\Services\TaskFlow;
use App\Services\TaskSnapshotService;
use App\TaskBoard;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TaskMetricsSourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_planning_backlog_includes_ready_cards_in_backlog_stage_without_polluting_sprint_rows(): void
    {
        $this->useMetrics();
        $ready = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Backlog', 'type' => 'Melhoria']);
        Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Roadmap']);
        Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Backlog', 'archived_at' => now()]);
        $snapshot = app(TaskSnapshotService::class)->snapshot();
        $this->assertSame([(string) $ready->id], array_column($snapshot['backlog'], 'Id'));
        $this->assertSame([], $snapshot['rows']);
        Http::assertNothingSent();
    }

    private function useMetrics(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00', 'America/Sao_Paulo'));
    }

    public function test_sync_reads_local_tasks_without_monday_credentials_or_column_mapping(): void
    {
        $this->useMetrics();
        $sprint = Sprint::factory()->create(['number' => 42, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-11']);
        $other = Sprint::factory()->create(['number' => 43, 'starts_on' => '2026-12-14', 'ends_on' => '2026-12-25']);
        $owner = User::factory()->create(['name' => 'Ana']);
        $epic = Epic::factory()->create(['name' => 'Pagamentos']);
        $task = Task::factory()->create([
            'name' => 'Ajustar pagamento', 'status' => 'Em andamento', 'epic_id' => $epic->id,
            'estimate_hours' => 8, 'real_hours' => 3, 'client' => 'ACME', 'monday_item_id' => '999999',
            'production_bug' => true, 'rework' => true, 'new_feature' => true,
        ]);
        $task->syncAssignees([$owner->id]);
        $task->syncSprints([$sprint->id, $other->id]);
        $viewer = User::factory()->withScreens(Screen::Dashboard)->create();

        $response = $this->actingAs($viewer)->postJson('/api/sync')->assertOk();

        $response->assertJsonPath('source', 'metrics')->assertJsonPath('fetched', 1)->assertJsonCount(2, 'rows')
            ->assertJsonPath('rows.0.Id', (string) $task->id)->assertJsonPath('rows.0.TaskId', $task->id)
            ->assertJsonPath('rows.0.MondayId', '999999')->assertJsonPath('rows.0.Url', '/tarefas?task='.$task->id)
            ->assertJsonPath('rows.0.Responsavel', 'Ana')->assertJsonPath('rows.0.EstH', 8)
            ->assertJsonPath('rows.0.RealH', 3)->assertJsonPath('rows.0.Epico', 'Pagamentos')
            ->assertJsonPath('rows.0.BugProducao', true)->assertJsonPath('rows.0.Retrabalho', true)
            ->assertJsonPath('rows.0.ValorAgregado', true)->assertJsonPath('rows.0.Sprint', 42)
            ->assertJsonPath('rows.1.Sprint', 43)->assertJsonPath('refreshing', false);
        $this->getJson('/api/config')->assertOk()->assertJsonPath('tasksSource', 'metrics')->assertJsonPath('hasToken', false);
        Http::assertNothingSent();
    }

    public function test_empty_metrics_database_does_not_reuse_a_cached_monday_snapshot(): void
    {
        $this->useMetrics();
        Cache::forever(MondaySnapshotService::CACHE_KEY, ['syncedAt' => now()->toIso8601String(), 'rows' => [['Id' => '99', 'Nome' => 'Monday', 'Sprint' => 16]]]);
        $viewer = User::factory()->withScreens(Screen::Dashboard)->create();

        $this->actingAs($viewer)->postJson('/api/sync', ['force' => true])->assertOk()
            ->assertJsonPath('source', 'metrics')->assertJsonCount(0, 'rows')->assertJsonPath('fetched', 0);

        Http::assertNothingSent();
    }

    public function test_snapshot_keeps_unlinked_historical_owners_and_respects_local_changes(): void
    {
        $this->useMetrics();
        $sprint = Sprint::factory()->create();
        $task = Task::factory()->create([
            'monday_item_id' => '1000',
            'monday_people' => [['id' => '77', 'name' => 'Ana no Monday'], ['id' => '88', 'name' => 'Pessoa do histórico']],
        ]);
        $task->sprints()->attach($sprint);
        $snapshot = app(TaskSnapshotService::class);

        $this->assertSame('Ana no Monday, Pessoa do histórico', $snapshot->snapshot()['rows'][0]['Responsavel']);

        $owner = User::factory()->create(['name' => 'Ana no Metrics', 'monday_user_id' => '77']);
        $this->assertSame('Ana no Metrics, Pessoa do histórico', $snapshot->snapshot()['rows'][0]['Responsavel']);
        $this->assertSame('Ana no Monday, Pessoa do histórico', $snapshot->historyRows()[0]['Responsavel']);

        $this->assertSame([$owner->id], $task->assignees()->pluck('users.id')->all());

        $task->syncAssignees([]);
        $this->assertSame('', $snapshot->snapshot()['rows'][0]['Responsavel']);
        $task->syncAssignees([$owner->id]);
        $this->assertSame('Ana no Metrics', $snapshot->snapshot()['rows'][0]['Responsavel']);
        Http::assertNothingSent();
    }

    public function test_current_rows_exclude_archived_deleted_and_other_boards_and_split_unassigned_tasks(): void
    {
        $this->useMetrics();
        Task::factory()->create(['archived_at' => now()]);
        Task::factory()->create()->delete();
        Task::factory()->inBoard(TaskBoard::Funnel)->create();
        Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Roadmap']);
        $support = Task::factory()->create(['type' => 'Suporte']);
        $backlog = Task::factory()->create(['status' => 'Backlog', 'type' => 'Melhoria']);

        $snapshot = app(TaskSnapshotService::class)->snapshot();

        $this->assertSame([], $snapshot['rows']);
        $this->assertSame(2, $snapshot['fetched']);
        $this->assertSame(2, $snapshot['skipped']);
        $this->assertSame([(string) $support->id], array_column($snapshot['unassignedSupport'], 'Id'));
        $this->assertSame([(string) $backlog->id], array_column($snapshot['backlog'], 'Id'));
        Http::assertNothingSent();
    }

    public function test_metrics_data_and_kpis_use_the_same_live_local_rows(): void
    {
        $this->useMetrics();
        $sprint = Sprint::factory()->create(['number' => 42, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-11']);
        $task = Task::factory()->create(['status' => 'Implementado']);
        $task->syncSprints([$sprint->id]);

        $data = MetricsData::load(app(MondaySnapshotService::class));
        $metrics = (new SprintKpis($data))->metricsOf($data->rowsOf(42));

        $this->assertSame([42], $data->sprints);
        $this->assertSame(1, $metrics['tot']);
        $this->assertSame(1, $metrics['done']);
        $this->assertSame(100, $metrics['conclusao']);
        Http::assertNothingSent();
    }

    public function test_moving_a_task_to_the_next_sprint_does_not_change_closed_sprint_values(): void
    {
        $this->useMetrics();
        $this->travelTo(Carbon::parse('2026-11-23 09:00:00', 'America/Sao_Paulo'));
        $closed = Sprint::factory()->create(['number' => 41, 'starts_on' => '2026-11-23', 'ends_on' => '2026-11-27', 'completed_at' => '2026-11-30 12:00:00']);
        $current = Sprint::factory()->create(['number' => 42, 'starts_on' => '2026-11-30', 'ends_on' => '2026-12-11']);
        $task = Task::factory()->create(['status' => 'Backlog', 'estimate_hours' => 4, 'real_hours' => 0]);
        $task->syncSprints([$closed->id]);
        $this->travelTo(Carbon::parse('2026-11-25 15:00:00', 'America/Sao_Paulo'));
        $task->update(['status' => 'Implementado', 'real_hours' => 3]);
        $this->travelTo(Carbon::parse('2026-12-01 09:00:00', 'America/Sao_Paulo'));
        $task->syncSprints([$current->id]);
        $task->update(['status' => 'Em andamento', 'estimate_hours' => 8, 'real_hours' => 5]);
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00', 'America/Sao_Paulo'));
        $snapshots = app(MondaySnapshotService::class);

        $snapshot = $snapshots->withFrozenSprints($snapshots->latest(MondayConnection::current(), 60), MondayConnection::current());
        $old = collect($snapshot['rows'])->firstWhere('Sprint', 41);
        $live = collect($snapshot['rows'])->firstWhere('Sprint', 42);

        $this->assertSame('Implementado', $old['Status']);
        $this->assertSame(4.0, $old['EstH']);
        $this->assertSame(3.0, $old['RealH']);
        $this->assertSame('2026-11-30', $old['AsOf']);
        $this->assertSame('Em andamento', $live['Status']);
        $this->assertSame(8.0, $live['EstH']);
        $this->assertSame(5.0, $live['RealH']);
        Http::assertNothingSent();
    }

    public function test_timeline_tracks_archival_deletion_and_restoration_without_erasing_previous_membership(): void
    {
        $this->useMetrics();
        $this->travelTo(Carbon::parse('2026-12-01 08:00:00', 'America/Sao_Paulo'));
        $sprint = Sprint::factory()->create(['number' => 42]);
        $task = Task::factory()->create();
        $task->syncSprints([$sprint->id]);
        $this->travelTo(Carbon::parse('2026-12-01 12:00:00', 'America/Sao_Paulo'));
        $task->update(['archived_at' => now()]);
        $this->travelTo(Carbon::parse('2026-12-01 14:00:00', 'America/Sao_Paulo'));
        $task->update(['archived_at' => null]);
        $this->travelTo(Carbon::parse('2026-12-01 16:00:00', 'America/Sao_Paulo'));
        $task->delete();
        $this->travelTo(Carbon::parse('2026-12-01 18:00:00', 'America/Sao_Paulo'));
        $task->restore();
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00', 'America/Sao_Paulo'));
        $timeline = SprintTimeline::fromDatabase(app(TaskSnapshotService::class)->snapshot(), MondayConnection::current());

        $this->assertTrue($timeline->isMemberAt((string) $task->id, 42, CarbonImmutable::parse('2026-12-01 10:00:00', 'America/Sao_Paulo')));
        $this->assertFalse($timeline->isMemberAt((string) $task->id, 42, CarbonImmutable::parse('2026-12-01 13:00:00', 'America/Sao_Paulo')));
        $this->assertTrue($timeline->isMemberAt((string) $task->id, 42, CarbonImmutable::parse('2026-12-01 15:00:00', 'America/Sao_Paulo')));
        $this->assertFalse($timeline->isMemberAt((string) $task->id, 42, CarbonImmutable::parse('2026-12-01 17:00:00', 'America/Sao_Paulo')));
        $this->assertTrue($timeline->isMemberAt((string) $task->id, 42, CarbonImmutable::parse('2026-12-01 19:00:00', 'America/Sao_Paulo')));
        Http::assertNothingSent();
    }

    public function test_timeline_keeps_the_old_sprint_of_a_task_moved_out_of_the_tasks_board(): void
    {
        $this->useMetrics();
        $this->travelTo(Carbon::parse('2026-12-01 08:00:00', 'America/Sao_Paulo'));
        $sprint = Sprint::factory()->create(['number' => 42]);
        $task = Task::factory()->create();
        $task->syncSprints([$sprint->id]);
        $this->travelTo(Carbon::parse('2026-12-02 09:00:00', 'America/Sao_Paulo'));
        $task->update(['board' => TaskBoard::Backlog]);
        $snapshot = app(TaskSnapshotService::class)->snapshot();
        $timeline = SprintTimeline::fromDatabase($snapshot, MondayConnection::current());

        $this->assertSame([], $snapshot['rows']);
        $this->assertTrue($timeline->isMemberAt((string) $task->id, 42, CarbonImmutable::parse('2026-12-01 18:00:00', 'America/Sao_Paulo')));
        $this->assertFalse($timeline->isMemberAt((string) $task->id, 42, CarbonImmutable::parse('2026-12-02 12:00:00', 'America/Sao_Paulo')));
        Http::assertNothingSent();
    }

    public function test_task_planned_without_a_copy_joins_the_sprint_at_the_planning_and_counts_like_any_task(): void
    {
        $this->useMetrics();
        $this->travelTo(Carbon::parse('2026-12-01 08:00:00', 'America/Sao_Paulo'));
        $sprint = Sprint::factory()->create(['number' => 42, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-11']);
        $item = Task::factory()->inBoard(TaskBoard::Backlog)->create(['estimate_hours' => 5]);
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00', 'America/Sao_Paulo'));
        app(TaskFlow::class)->toExecution($item, null, $sprint, User::factory()->create());
        $this->travelTo(Carbon::parse('2026-12-01 15:00:00', 'America/Sao_Paulo'));
        $item->update(['status' => 'Implementado', 'real_hours' => 4]);
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00', 'America/Sao_Paulo'));
        $snapshot = app(TaskSnapshotService::class)->snapshot();
        $timeline = SprintTimeline::fromDatabase($snapshot, MondayConnection::current());
        $data = MetricsData::load(app(MondaySnapshotService::class));
        $metrics = (new SprintKpis($data))->metricsOf($data->rowsOf(42));

        $this->assertSame([[(string) $item->id, 42, 5.0, 4.0]], array_map(fn (array $row): array => [$row['Id'], $row['Sprint'], (float) $row['EstH'], (float) $row['RealH']], $snapshot['rows']));
        $this->assertFalse($timeline->isMemberAt((string) $item->id, 42, CarbonImmutable::parse('2026-12-01 09:00:00', 'America/Sao_Paulo')));
        $this->assertTrue($timeline->isMemberAt((string) $item->id, 42, CarbonImmutable::parse('2026-12-01 11:00:00', 'America/Sao_Paulo')));
        $this->assertSame([1, 1], [$metrics['tot'], $metrics['done']]);
        Http::assertNothingSent();
    }

    public function test_chart_endpoints_return_unavailable_for_a_sprint_without_dates(): void
    {
        $this->useMetrics();
        Sprint::factory()->create(['number' => 42, 'starts_on' => null, 'ends_on' => null]);
        $viewer = User::factory()->withScreens(Screen::Burndown, Screen::ControlTower)->create();
        $this->actingAs($viewer);

        $this->getJson('/api/burndown?sprint=42')->assertOk()->assertJsonPath('available', false);
        $this->getJson('/api/control-tower?sprint=42')->assertOk()->assertJsonPath('available', false);

        Http::assertNothingSent();
    }

    public function test_burndown_uses_local_status_changes_and_is_not_stale_after_an_update(): void
    {
        $this->useMetrics();
        $this->travelTo(Carbon::parse('2026-12-01 08:00:00', 'America/Sao_Paulo'));
        $sprint = Sprint::factory()->create(['number' => 42, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-11']);
        $task = Task::factory()->create(['status' => 'Backlog']);
        $task->syncSprints([$sprint->id]);
        $this->travelTo(Carbon::parse('2026-12-02 09:00:00', 'America/Sao_Paulo'));
        $viewer = User::factory()->withScreens(Screen::Burndown, Screen::ControlTower)->create();
        $this->actingAs($viewer);
        $this->getJson('/api/burndown?sprint=42')->assertOk()->assertJsonPath('available', true)->assertJsonPath('panels.0.points.1.done', 0);
        $task->update(['status' => 'Implementado']);

        $this->getJson('/api/burndown?sprint=42')->assertOk()->assertJsonPath('panels.0.points.0.done', 0)->assertJsonPath('panels.0.points.1.done', 1);
        $this->getJson('/api/control-tower?sprint=42')->assertOk()->assertJsonPath('available', true);

        Http::assertNothingSent();
    }

    public function test_board_tabs_and_background_refresh_do_not_require_or_call_monday(): void
    {
        $this->useMetrics();
        $demand = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $backlog = Task::factory()->inBoard(TaskBoard::Backlog)->create();
        $viewer = User::factory()->withScreens(Screen::RawData)->create();
        $this->actingAs($viewer);

        $this->getJson('/api/board-tabs/roadmap')->assertOk()->assertJsonPath('source', 'metrics')->assertJsonPath('rows.0.TaskId', $demand->id);
        $this->getJson('/api/board-tabs/backlog')->assertOk()->assertJsonPath('rows.0.TaskId', $backlog->id);
        $snapshots = app(MondaySnapshotService::class);
        $connection = MondayConnection::current();
        $this->assertNull($snapshots->refreshInBackground($connection, 60));
        $snapshots->refreshBoardTabInBackground($connection, 'backlog', 60);
        $this->assertFalse($snapshots->fetchedFresh);
        $this->assertFalse($snapshots->stale);
        Http::assertNothingSent();
    }

    public function test_revised_remaining_effort_and_impediment_are_preserved_in_the_local_source(): void
    {
        $this->useMetrics();
        $sprint = Sprint::factory()->create(['number' => 42, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-11']);
        $task = Task::factory()->create([
            'estimate_hours' => 8, 'real_hours' => 6, 'remaining_hours' => 5,
            'impediment' => 'Aguardando acesso', 'module' => 'Pagamentos',
        ]);
        $task->syncSprints([$sprint->id]);

        $data = MetricsData::load(app(MondaySnapshotService::class));

        $this->assertSame(5.0, $data->rows[0]['RemainingH']);
        $this->assertSame('Aguardando acesso', $data->rows[0]['Impedimento']);
        $this->assertSame('Pagamentos', $data->rows[0]['Modulo']);
        $this->assertSame(300, (new Daily($data))->remainingOf($data->rows[0]));
        Http::assertNothingSent();
    }

    public function test_local_and_legacy_converters_produce_the_same_kpis_for_the_same_sprint(): void
    {
        $this->useMetrics();
        $sprint = Sprint::factory()->create(['number' => 42, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-11']);
        $task = Task::factory()->create([
            'name' => 'Ajustar pagamento', 'status' => 'Implementado', 'type' => 'Bug', 'priority' => 'Crítica',
            'planned' => 'Não Planejado', 'estimate_hours' => 8, 'real_hours' => 6,
            'rework' => true, 'production_bug' => true, 'new_feature' => false,
        ]);
        $task->syncSprints([$sprint->id]);
        $fields = [
            'Status' => 'Implementado', 'Tipo' => 'Bug', 'Prioridade' => 'Crítica', 'Sprint' => 'Sprint 42',
            'Planejada' => 'Não Planejado', 'EstH' => '8', 'RealH' => '6', 'Retrabalho' => 'Sim', 'BugProducao' => 'Sim',
        ];
        $columns = [];
        foreach ($fields as $id => $text) {
            $columns[] = ['id' => $id, 'text' => $text];
        }
        $legacy = app(MondayService::class)->convertItems([
            ['id' => (string) $task->id, 'name' => 'Ajustar pagamento', 'column_values' => $columns],
        ], array_combine(array_keys($fields), array_keys($fields)));
        $current = app(TaskSnapshotService::class)->snapshot();
        $legacyKpis = new SprintKpis(new MetricsData($legacy['rows']));
        $currentKpis = new SprintKpis(new MetricsData($current['rows']));

        $this->assertSame($legacyKpis->metricsOf($legacy['rows']), $currentKpis->metricsOf($current['rows']));
        Http::assertNothingSent();
    }

    public function test_local_snapshot_relations_do_not_add_queries_per_task(): void
    {
        $this->useMetrics();
        $sprint = Sprint::factory()->create();
        $owner = User::factory()->create();
        $task = Task::factory()->create();
        $task->syncSprints([$sprint->id]);
        $task->syncAssignees([$owner->id]);
        DB::enableQueryLog();
        app(TaskSnapshotService::class)->snapshot();
        $oneTask = count(DB::getQueryLog());
        DB::disableQueryLog();
        Task::factory()->count(5)->create()->each(function (Task $task) use ($sprint, $owner): void {
            $task->syncSprints([$sprint->id]);
            $task->syncAssignees([$owner->id]);
        });
        DB::flushQueryLog();
        DB::enableQueryLog();

        $snapshot = app(TaskSnapshotService::class)->snapshot();

        $this->assertCount(6, $snapshot['rows']);
        $this->assertSame($oneTask, count(DB::getQueryLog()));
        DB::disableQueryLog();
        Http::assertNothingSent();
    }
}
