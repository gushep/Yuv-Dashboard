<?php

namespace Tests\Feature;

use App\Models\BoardAutomation;
use App\Models\BoardColumn;
use App\Models\Task;
use App\Models\TaskSavedView;
use App\Models\TaskViewDraft;
use App\Services\BoardColumns;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnifyTaskFlowIntoSingleBoardTest extends TestCase
{
    use RefreshDatabase;

    private const FUNNEL_RULE = ['column' => 'status', 'operator' => 'is', 'value' => ['Novo', 'Necessita Informações', 'Mockup Pendente', 'Dependencia externa', 'Aguardando Validação', 'Validado', 'Adicionado no backlog']];

    private const BACKLOG_RULE = ['column' => 'status', 'operator' => 'is', 'value' => ['Preparado', 'Mockup', 'Refinamento Tecnico', 'Adicionado ao Backlog', 'Ag. Validação']];

    private const NO_SPRINT_RULE = ['column' => 'sprints', 'operator' => 'empty'];

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_15_142000_unify_task_flow_into_single_board.php'))->up();
    }

    public function test_origins_are_archived_along_the_chain_only_when_a_copy_is_still_active(): void
    {
        $chained = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $archivedBacklog = Task::factory()->inBoard(TaskBoard::Backlog)->create(['demand_id' => $chained->id, 'archived_at' => now()->subDay()]);
        Task::factory()->create(['demand_id' => $archivedBacklog->id]);
        $approved = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $backlogItem = Task::factory()->inBoard(TaskBoard::Backlog)->create(['demand_id' => $approved->id]);
        $withArchivedCopy = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        Task::factory()->create(['demand_id' => $withArchivedCopy->id, 'archived_at' => now()]);
        $withDeletedCopy = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        Task::factory()->create(['demand_id' => $withDeletedCopy->id])->delete();
        $alone = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $boards = Task::withTrashed()->pluck('board', 'id')->all();

        $this->migrate();
        $this->migrate();

        $this->assertNotNull($chained->fresh()->archived_at);
        $this->assertNotNull($approved->fresh()->archived_at);
        $this->assertNull($backlogItem->fresh()->archived_at);
        $this->assertSame([null, null, null], [$withArchivedCopy->fresh()->archived_at, $withDeletedCopy->fresh()->archived_at, $alone->fresh()->archived_at]);
        $this->assertTrue($archivedBacklog->fresh()->archived_at->lt(now()->subHour()), 'A origem já arquivada não muda.');
        $this->assertSame(1, $chained->events()->where('field', 'archived_at')->where('source', 'import')->count());
        $this->assertSame($boards, Task::withTrashed()->pluck('board', 'id')->all());
        $this->assertSame(0, Task::query()->whereHas('events', fn ($events) => $events->where('field', 'board'))->count());
    }

    public function test_board_conditions_of_views_and_drafts_become_stage_conditions(): void
    {
        $sprint = ['column' => 'sprints', 'operator' => 'is', 'value' => ['current']];
        $tasks = TaskSavedView::factory()->shared()->create(['config' => [
            'filter' => ['conjunction' => 'and', 'rules' => [$sprint, ['column' => 'board', 'operator' => 'is', 'value' => ['tarefas']]]],
            'groupBy' => 'board', 'sort' => ['key' => 'board', 'direction' => 'desc'], 'hiddenColumns' => ['board', 'client'], 'columnOrder' => ['name', 'board'],
        ]]);
        $roadmap = TaskSavedView::factory()->shared()->create(['config' => ['filter' => ['conjunction' => 'and', 'rules' => [['column' => 'board', 'operator' => 'is', 'value' => ['funil']]]]]]);
        $backlog = TaskSavedView::factory()->create(['config' => ['filter' => ['conjunction' => 'or', 'rules' => [$sprint, ['column' => 'board', 'operator' => 'is', 'value' => ['backlog']]]]]]);
        $draft = TaskViewDraft::factory()->create(['config' => ['filter' => ['conjunction' => 'and', 'rules' => [['column' => 'board', 'operator' => 'is', 'value' => ['backlog']]]]]]);
        $untouched = TaskSavedView::factory()->create(['config' => ['filter' => ['conjunction' => 'and', 'rules' => [$sprint]], 'groupBy' => 'status']]);
        $before = $untouched->fresh()->updated_at;

        $this->migrate();
        $this->migrate();

        $this->assertSame([
            'filter' => ['conjunction' => 'and', 'rules' => [$sprint]],
            'groupBy' => 'status', 'sort' => ['key' => 'position', 'direction' => 'asc'], 'hiddenColumns' => ['client'], 'columnOrder' => ['name'],
        ], $tasks->fresh()->config);
        $this->assertSame(['conjunction' => 'and', 'rules' => [self::FUNNEL_RULE]], $roadmap->fresh()->config['filter']);
        $this->assertSame(['conjunction' => 'or', 'rules' => [$sprint, ['conjunction' => 'and', 'rules' => [self::BACKLOG_RULE, self::NO_SPRINT_RULE]]]], $backlog->fresh()->config['filter']);
        $this->assertSame(['conjunction' => 'and', 'rules' => [self::BACKLOG_RULE, self::NO_SPRINT_RULE]], $draft->fresh()->config['filter']);
        $this->assertEquals($before, $untouched->fresh()->updated_at);
    }

    public function test_derive_actions_leave_the_rules_and_rules_repeated_across_boards_stay_on_only_in_tarefas(): void
    {
        $comment = ['type' => 'comment', 'text' => 'Revisar'];
        $derive = ['type' => 'derive', 'board' => 'backlog', 'status' => null];
        $onlyDerive = BoardAutomation::factory()->inBoard(TaskBoard::Funnel)->doing([$derive])->create();
        $mixed = BoardAutomation::factory()->inBoard(TaskBoard::Funnel)->doing([$derive, $comment])
            ->triggeredBy(['type' => 'status_changed', 'to' => ['Validado'], 'on_create' => false])->create();
        BoardAutomation::query()->update(['enabled' => true]);

        $this->migrate();
        $this->migrate();

        $this->assertSame([[], false], [$onlyDerive->fresh()->actions, $onlyDerive->fresh()->enabled]);
        $this->assertSame([[$comment], true], [$mixed->fresh()->actions, $mixed->fresh()->enabled]);
        $dateRules = BoardAutomation::query()->where('name', 'Data de início ao entrar em andamento')->pluck('enabled', 'board')->sortKeys()->all();
        $this->assertSame(['tarefas' => true], $dateRules, 'As cópias de Funil e Backlog já foram apagadas; a de Tarefas segue ligada.');
        $this->assertTrue(BoardAutomation::query()->where('name', 'Demanda nova entra como Novo')->value('enabled'), 'Regra só do Funil continua ligada.');
    }

    public function test_fixed_columns_of_the_funnel_and_the_backlog_are_archived_and_the_tarefas_set_stays(): void
    {
        $columns = app(BoardColumns::class);
        foreach (TaskBoard::cases() as $board) {
            foreach (array_keys(BoardColumns::SYSTEM) as $position => $key) {
                BoardColumn::query()->firstOrCreate(['board' => $board->value, 'key' => $key], ['label' => $key, 'type' => BoardColumns::SYSTEM[$key][1], 'position' => $position, 'is_system' => true]);
            }
        }
        $custom = BoardColumn::factory()->create();

        $this->migrate();

        $this->assertSame(0, BoardColumn::query()->whereIn('board', ['funil', 'backlog'])->whereNull('archived_at')->count());
        $this->assertSame(count(BoardColumns::SYSTEM), BoardColumn::query()->where('board', 'tarefas')->where('is_system', true)->whereNull('archived_at')->count());
        $this->assertNull($custom->fresh()->archived_at);
        $this->assertSame(count(BoardColumns::SYSTEM) + 1, $columns->columns(TaskBoard::Funnel)->count());
    }
}
