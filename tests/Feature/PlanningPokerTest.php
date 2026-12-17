<?php

namespace Tests\Feature;

use App\Models\MondayActivityEvent;
use App\Models\MondayConnection;
use App\Models\PlanningRound;
use App\Models\PlanningSession;
use App\Models\PlanningVote;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\User;
use App\PlanningStatus;
use App\Screen;
use App\Services\MondayService;
use App\Services\MondaySnapshotService;
use App\Services\PlanningService;
use App\TaskBoard;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlanningPokerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'America/Sao_Paulo'));
        $connection = MondayConnection::current();
        $connection->board_id = '123';
        $connection->token = 'token-secreto';
        $connection->column_map = ['Sprint' => 'task_sprint', 'Status' => 'task_status', 'Tipo' => 'task_type', 'EstH' => 'est_col'];
        $connection->save();
        Cache::put(MondaySnapshotService::CACHE_KEY, [
            'syncedAt' => now()->toIso8601String(),
            'rows' => [
                ['Id' => '10', 'Url' => '', 'Nome' => 'Relatório de frota', 'Tipo' => 'Melhoria', 'Status' => 'Implementado', 'Responsavel' => 'Ana', 'Sprint' => 19, 'EstH' => 8.0, 'RealH' => 10.5],
                ['Id' => '11', 'Url' => '', 'Nome' => 'Ajuste de filtro', 'Tipo' => 'Bug', 'Status' => 'Implementado', 'Responsavel' => 'Bruno', 'Sprint' => 19, 'EstH' => 2.0, 'RealH' => 1.5],
                ['Id' => '12', 'Url' => '', 'Nome' => 'Card cancelado', 'Tipo' => 'Bug', 'Status' => 'Cancelado', 'Responsavel' => 'Bruno', 'Sprint' => 19, 'EstH' => 5.0, 'RealH' => 0.0],
                ['Id' => '13', 'Url' => '', 'Nome' => 'Tela antiga', 'Tipo' => 'Melhoria', 'Status' => 'Implementado', 'Responsavel' => 'Ana', 'Sprint' => 18, 'EstH' => 3.0, 'RealH' => 4.0],
            ],
            'sprints' => [
                ['number' => 18, 'name' => 'Sprint 18', 'start' => '2026-10-13', 'end' => '2026-10-24', 'source' => ''],
                ['number' => 19, 'name' => 'Sprint 19', 'start' => '2026-10-27', 'end' => '2026-11-10', 'source' => ''],
                ['number' => 20, 'name' => 'Sprint 20', 'start' => '2026-11-11', 'end' => '2026-11-24', 'source' => ''],
            ],
            'sprintItems' => [],
            'backlog' => [
                ['Id' => '901', 'Url' => 'https://monday.com/boards/123/pulses/901', 'Nome' => 'Relatório de jornada', 'Responsavel' => 'Ana', 'Status' => 'Pronto para começar', 'Prioridade' => 'Alta', 'Tipo' => 'Funcionalidade', 'Sprint' => null, 'EstH' => 8.0, 'Cliente' => 'YUV'],
            ],
        ], 3600);
        Http::preventStrayRequests();
    }

    public function test_metrics_backlog_card_can_be_played_estimated_and_sent_to_sprint_at_close(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        $sprint = Sprint::factory()->create(['number' => 20]);
        $user = User::factory()->withScreens(Screen::Planning, Screen::RawData)->scrumMaster()->withTaskPermissions(['view', 'edit', 'comment'])->create();
        $session = PlanningSession::factory()->create(['sprint' => 20, 'started_by' => $user->id]);
        $card = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Backlog', 'type' => 'Melhoria', 'estimate_hours' => 8]);
        $this->actingAs($user)->postJson(route('planning.rounds.store', $session), ['item' => (string) $card->id])->assertOk();
        $round = $session->rounds()->firstOrFail();
        $round->update(['status' => PlanningStatus::Revealed, 'average' => 5]);
        $this->postJson(route('planning.rounds.decide', $round), ['source' => 'planning'])->assertOk();
        $this->assertSame(5.0, (float) $card->fresh()->estimate_hours);
        $this->assertSame(0, $card->sprints()->count());
        $this->postJson(route('planning.sessions.close', $session), ['goal' => 'Concluir filtro'])->assertOk();
        $this->assertSame(TaskBoard::Tasks, $card->fresh()->board);
        $this->assertDatabaseHas('sprint_task', ['task_id' => $card->id, 'sprint_id' => $sprint->id]);
        Http::assertNothingSent();
    }

    public function test_closing_metrics_planning_moves_estimated_backlog_cards_into_execution_and_skips_removed_cards(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        $sprint = Sprint::factory()->create(['number' => 20]);
        $user = User::factory()->withScreens(Screen::Planning, Screen::RawData)->scrumMaster()->withTaskPermissions(['view', 'edit', 'comment'])->create();
        $session = PlanningSession::factory()->create(['sprint' => 20, 'started_by' => $user->id]);
        $card = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Backlog', 'planned' => 'N?o Planejado']);
        $removed = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Backlog', 'archived_at' => now()]);
        foreach ([$card, $removed] as $task) {
            PlanningRound::factory()->for($session, 'session')->create(['item_id' => (string) $task->id,
                'item_url' => '/tarefas?task='.$task->id, 'status' => PlanningStatus::Closed, 'final_estimate' => 5]);
        }
        $this->actingAs($user)->postJson(route('planning.sessions.close', $session), ['goal' => 'Entregar filtro'])->assertOk();
        $this->assertSame(TaskBoard::Tasks, $card->fresh()->board);
        $this->assertSame('A fazer', $card->fresh()->status);
        $this->assertSame('Planejada', $card->fresh()->planned);
        $this->assertDatabaseHas('sprint_task', ['task_id' => $card->id, 'sprint_id' => $sprint->id]);
        $this->assertSame(0, $removed->sprints()->count());
        Http::assertNothingSent();
    }

    public function test_closing_metrics_planning_does_not_assign_cards_to_completed_sprint(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        Sprint::factory()->create(['number' => 20, 'completed_at' => now()]);
        $card = Task::factory()->inBoard(TaskBoard::Backlog)->create(['status' => 'Backlog']);
        $session = PlanningSession::factory()->create(['sprint' => 20]);
        PlanningRound::factory()->for($session, 'session')->create(['item_id' => (string) $card->id,
            'item_url' => '/tarefas?task='.$card->id, 'status' => PlanningStatus::Closed, 'final_estimate' => 5]);
        app(PlanningService::class)->closeTable($session, 'Objetivo');
        $this->assertSame('Backlog', $card->fresh()->status);
        $this->assertSame(0, $card->sprints()->count());
        Http::assertNothingSent();
    }

    public function test_screen_and_maestro_scrum_permissions_guard_the_planning(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Dashboard)->scrumMaster()->create());
        $this->getJson(route('planning.show'))->assertForbidden();

        $round = PlanningRound::factory()->create();
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->create());
        $this->getJson(route('planning.show'))->assertOk()->assertJsonPath('canConduct', false)->assertJsonPath('hand', null);
        $this->postJson(route('planning.sessions.store'), ['sprint' => 20])->assertForbidden();
        $this->postJson(route('planning.sessions.close', $round->session))->assertForbidden();
        $this->postJson(route('planning.rounds.store', $round->session), ['item' => '901'])->assertForbidden();
        foreach (['planning.rounds.estimate', 'planning.rounds.reveal', 'planning.rounds.cancel'] as $route) {
            $this->postJson(route($route, $round))->assertForbidden();
        }
        $this->postJson(route('planning.rounds.decide', $round), ['source' => 'planning'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_history_lists_the_last_sprints_with_their_tasks_and_planned_and_executed_hours(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->create());

        $this->getJson(route('planning.history'))->assertOk()
            ->assertJsonPath('sprints.0.number', 19)
            ->assertJsonPath('sprints.0.cards', 2)
            ->assertJsonPath('sprints.0.plannedHours', 10)
            ->assertJsonPath('sprints.0.executedHours', 12)
            ->assertJsonPath('sprints.0.tasks.0.name', 'Relatório de frota')
            ->assertJsonPath('sprints.0.tasks.0.planned', 8)
            ->assertJsonPath('sprints.0.tasks.0.executed', 10.5)
            ->assertJsonPath('sprints.1.number', 18)
            ->assertJsonCount(2, 'sprints');
    }

    public function test_history_tells_which_sprint_is_in_progress_and_which_had_a_planning(): void
    {
        $session = PlanningSession::factory()->create(['sprint' => 18, 'sprint_name' => 'Sprint 18', 'status' => PlanningSession::CLOSED]);
        PlanningRound::factory()->for($session, 'session')->count(2)->create(['status' => PlanningStatus::Closed, 'final_estimate' => 5]);
        PlanningRound::factory()->for($session, 'session')->create(['status' => PlanningStatus::Canceled]);
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->create());

        $this->getJson(route('planning.history'))->assertOk()
            ->assertJsonPath('sprints.0.number', 19)
            ->assertJsonPath('sprints.0.current', true)
            ->assertJsonPath('sprints.0.planning', null)
            ->assertJsonPath('sprints.1.number', 18)
            ->assertJsonPath('sprints.1.current', false)
            ->assertJsonPath('sprints.1.planning.open', false)
            ->assertJsonPath('sprints.1.planning.estimated', 2)
            ->assertJsonPath('sprints.1.planning.goal', null);
    }

    public function test_the_planning_time_adds_up_every_time_the_table_is_opened_and_lists_who_was_there(): void
    {
        $master = User::factory()->withScreens(Screen::Planning)->scrumMaster()->create(['name' => 'Gustavo']);
        $estimator = User::factory()->withScreens(Screen::Planning)->estimator()->create(['name' => 'Ana']);
        $this->actingAs($master)->postJson(route('planning.sessions.store'), ['sprint' => 19])->assertOk();
        $session = PlanningSession::sole();
        $this->actingAs($estimator)->getJson(route('planning.show'))->assertOk();

        $this->travel(30)->minutes();
        $this->actingAs($master)->postJson(route('planning.sessions.close', $session), ['goal' => 'Objetivo'])->assertOk();
        // Reaberta mais tarde: o intervalo com a mesa fechada não conta, só os 10 minutos da nova abertura.
        $this->travel(15)->minutes();
        $this->postJson(route('planning.sessions.store'), ['sprint' => 19])->assertOk()->assertJsonPath('session.elapsedSeconds', 1800);
        $this->travel(10)->minutes();

        $this->getJson(route('planning.history'))->assertOk()
            ->assertJsonPath('sprints.0.planning.durationSeconds', 2400)
            ->assertJsonPath('sprints.0.planning.attendees', ['Ana', 'Gustavo']);
    }

    public function test_review_shows_how_the_planning_of_a_sprint_went_without_the_replaced_estimates(): void
    {
        $session = PlanningSession::factory()->create(['sprint' => 18, 'sprint_name' => 'Sprint 18', 'status' => PlanningSession::CLOSED, 'closed_at' => now()]);
        $replaced = PlanningRound::factory()->for($session, 'session')->create(['status' => PlanningStatus::Canceled, 'item_id' => '901', 'final_estimate' => 30]);
        $round = PlanningRound::factory()->for($session, 'session')->create([
            'status' => PlanningStatus::Closed, 'item_id' => '901', 'item_name' => 'Relatório de jornada', 'ai_estimate' => 8, 'average' => 6,
            'final_estimate' => 6, 'final_source' => 'planning', 'decision_note' => 'Reaproveita o filtro atual.', 'closed_at' => now(),
            'decided_by' => User::factory()->create(['name' => 'Gustavo'])->id,
        ]);
        PlanningVote::factory()->for($round, 'round')->for(User::factory()->create(['name' => 'Bruno']))->create(['hours' => 8]);
        PlanningVote::factory()->for($round, 'round')->for(User::factory()->create(['name' => 'Ana']))->create(['hours' => 4]);
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->create());

        $this->getJson(route('planning.review', 18))->assertOk()
            ->assertJsonCount(1, 'rounds')
            ->assertJsonPath('rounds.0.name', 'Relatório de jornada')
            ->assertJsonPath('rounds.0.finalEstimate', 6)
            ->assertJsonPath('rounds.0.aiEstimate', 8)
            ->assertJsonPath('rounds.0.decidedBy', 'Gustavo')
            ->assertJsonPath('rounds.0.note', 'Reaproveita o filtro atual.')
            ->assertJsonPath('rounds.0.votes', [['name' => 'Ana', 'hours' => 4], ['name' => 'Bruno', 'hours' => 8]])
            // A mesa daquela sprint, só para leitura: a carga do time com os cards da sprint.
            ->assertJsonPath('open', false)
            ->assertJsonPath('load.0.name', 'Ana')
            ->assertJsonPath('load.0.inSprint', 3)
            ->assertJsonPath('reserveHours', 0);
        $this->assertSame(PlanningStatus::Canceled, $replaced->fresh()->status);

        $this->getJson(route('planning.review', 17))->assertUnprocessable()->assertJsonPath('error', 'A Sprint 17 não está no cronograma de sprints do Monday.');
    }

    public function test_review_compares_each_estimated_card_with_its_owner_and_estimate_today_for_the_minutes(): void
    {
        $connection = MondayConnection::current();
        $connection->column_map = [...$connection->column_map, 'Responsavel' => 'task_owner'];
        $connection->save();
        $session = PlanningSession::factory()->create(['sprint' => 19, 'sprint_name' => 'Sprint 19', 'status' => PlanningSession::CLOSED, 'closed_at' => now()]);
        // Estimado com o Bruno como responsável; hoje o card é da Ana, com outra estimativa no Monday.
        PlanningRound::factory()->for($session, 'session')->create([
            'status' => PlanningStatus::Closed, 'item_id' => '10', 'item_name' => 'Relatório de frota', 'item_owner' => 'Bruno',
            'ai_estimate' => 10, 'average' => 7, 'final_estimate' => 6, 'final_source' => 'planning', 'closed_at' => now()->subHour(),
        ]);
        $change = fn (string $at) => MondayActivityEvent::factory()->create(['board_id' => '123', 'item_id' => '10', 'event' => 'update_column_value', 'column_id' => 'task_owner', 'occurred_at' => CarbonImmutable::parse($at, 'America/Sao_Paulo')->utc()]);
        $change('2026-11-10 08:00');
        $change('2026-11-10 09:30');
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->create());

        $this->getJson(route('planning.review', 19))->assertOk()
            ->assertJsonPath('rounds.0.itemId', '10')
            ->assertJsonPath('rounds.0.owner', 'Bruno')
            ->assertJsonPath('rounds.0.current.owner', 'Ana')
            ->assertJsonPath('rounds.0.current.estimate', 8)
            ->assertJsonPath('rounds.0.current.status', 'Implementado')
            ->assertJsonPath('rounds.0.current.inSprint', true)
            // Só a troca depois da estimativa (09:00) conta.
            ->assertJsonPath('rounds.0.current.ownerChanges', 1)
            ->assertJsonPath('rounds.0.current.ownerChangedAt', '2026-11-10T12:30:00+00:00')
            ->assertJsonCount(2, 'sprintCards')
            ->assertJsonPath('sprintCards.1.name', 'Ajuste de filtro');
    }

    public function test_review_of_a_sprint_planned_outside_the_app_shows_the_team_load_and_the_sprint_cards(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->create());

        $response = $this->getJson(route('planning.review', 19))->assertOk()
            ->assertJsonPath('recorded', false)
            ->assertJsonPath('name', 'Sprint 19')
            ->assertJsonCount(0, 'rounds')
            // O card cancelado fica de fora; os demais vêm com o Tempo estimado do Monday, do maior para o menor.
            ->assertJsonPath('cards', [
                ['name' => 'Relatório de frota', 'url' => null, 'owner' => 'Ana', 'type' => 'Melhoria', 'estimate' => 8],
                ['name' => 'Ajuste de filtro', 'url' => null, 'owner' => 'Bruno', 'type' => 'Bug', 'estimate' => 2],
            ]);
        $load = collect($response->json('load'))->keyBy('name');
        $this->assertEquals(8, $load['Ana']['inSprint']);
        $this->assertEquals(2, $load['Bruno']['inSprint']);
    }

    public function test_entering_the_table_of_a_sprint_in_progress_reopens_its_planning_with_the_estimates(): void
    {
        $session = PlanningSession::factory()->create(['sprint' => 19, 'sprint_name' => 'Sprint 19', 'status' => PlanningSession::CLOSED, 'closed_at' => now()]);
        PlanningRound::factory()->for($session, 'session')->create(['status' => PlanningStatus::Closed, 'item_id' => '901', 'final_estimate' => 5]);
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create());

        $this->postJson(route('planning.sessions.store'), ['sprint' => 19])->assertOk()
            ->assertJsonPath('session.id', $session->id)
            ->assertJsonCount(1, 'estimated');
        $this->assertSame(PlanningSession::OPEN, $session->fresh()->status);
        $this->assertSame(1, PlanningSession::count());

        // Entrar de novo na mesa que já está aberta não é erro.
        $this->postJson(route('planning.sessions.store'), ['sprint' => 19])->assertOk()->assertJsonPath('session.id', $session->id);
    }

    public function test_closing_the_planning_requires_the_sprint_goal_and_keeps_it_for_the_history(): void
    {
        $session = PlanningSession::factory()->create(['sprint' => 19, 'sprint_name' => 'Sprint 19']);
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create());

        $this->postJson(route('planning.sessions.close', $session), ['goal' => '  '])->assertUnprocessable()
            ->assertJsonValidationErrors(['goal' => 'Informe o objetivo da sprint para encerrar a planning.']);
        $this->assertSame(PlanningSession::OPEN, $session->fresh()->status);

        $this->postJson(route('planning.sessions.close', $session), ['goal' => "  Entregar o relatório de jornada\npara a Wisevia.  "])->assertOk();

        $this->assertSame("Entregar o relatório de jornada\npara a Wisevia.", $session->fresh()->goal);
        $this->getJson(route('planning.history'))->assertJsonPath('sprints.0.planning.goal', "Entregar o relatório de jornada\npara a Wisevia.");
        $this->getJson(route('planning.review', 19))->assertJsonPath('goal', "Entregar o relatório de jornada\npara a Wisevia.");

        // Reaberta, a mesa traz o objetivo para ser revisto antes de encerrar de novo.
        $this->postJson(route('planning.sessions.store'), ['sprint' => 19])->assertOk()->assertJsonPath('session.goal', "Entregar o relatório de jornada\npara a Wisevia.");
    }

    public function test_sprints_planned_before_the_goal_existed_have_no_goal(): void
    {
        PlanningSession::factory()->closed()->create(['sprint' => 18, 'sprint_name' => 'Sprint 18']);
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->create());

        $this->getJson(route('planning.history'))->assertOk()->assertJsonPath('sprints.1.planning.goal', null);
        $this->getJson(route('planning.review', 18))->assertOk()->assertJsonPath('goal', null);
    }

    public function test_cards_removed_from_the_board_after_being_estimated_leave_the_table_and_the_review(): void
    {
        $session = PlanningSession::factory()->create(['sprint' => 20, 'sprint_name' => 'Sprint 20']);
        $estimate = fn (string $id, string $name): PlanningRound => PlanningRound::factory()->for($session, 'session')
            ->create(['status' => PlanningStatus::Closed, 'item_id' => $id, 'item_name' => $name, 'item_owner' => 'Ana', 'final_estimate' => 4, 'closed_at' => now()]);
        $estimate('901', 'Relatório de jornada');
        $estimate('903', 'Criar tarefa');
        $estimate('904', 'Apagado e restaurado');
        $log = fn (string $id, string $event, int $minutes) => MondayActivityEvent::factory()->create(['board_id' => '123', 'item_id' => $id, 'event' => $event, 'occurred_at' => now()->addMinutes($minutes)]);
        $log('903', 'delete_pulse', 1);
        $log('904', 'delete_pulse', 1);
        $log('904', 'restore_pulse', 2);
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create());

        $this->getJson(route('planning.show'))->assertOk()
            ->assertJsonPath('estimated.*.itemId', ['901', '904'])
            ->assertJsonPath('load.0.planned', 8);
        $this->getJson(route('planning.review', 20))->assertOk()->assertJsonPath('rounds.*.itemId', ['901', '904']);
    }

    public function test_closing_the_planning_does_not_change_the_cards_on_monday(): void
    {
        $session = PlanningSession::factory()->create();
        PlanningRound::factory()->for($session, 'session')->create(['status' => PlanningStatus::Closed, 'item_id' => '901', 'item_name' => 'Relatório de jornada', 'final_estimate' => 6]);
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create());

        $this->postJson(route('planning.sessions.close', $session), ['goal' => 'Entregar o relatório de jornada.'])->assertOk()->assertJsonPath('session', null);

        Http::assertNothingSent();
        $this->assertSame(PlanningSession::CLOSED, $session->fresh()->status);
    }

    public function test_planning_a_new_sprint_requires_a_current_or_future_sprint_and_one_table_at_a_time(): void
    {
        $maestro = User::factory()->withScreens(Screen::Planning)->scrumMaster()->create(['name' => 'Gustavo']);
        $this->actingAs($maestro)->getJson(route('planning.show'))->assertOk()
            ->assertJsonPath('sprintOptions.0.number', 19)
            ->assertJsonPath('sprintOptions.1.number', 20);

        $this->postJson(route('planning.sessions.store'), [])->assertUnprocessable()->assertJsonValidationErrors(['sprint' => 'Escolha a sprint que vai ser planejada.']);
        $this->postJson(route('planning.sessions.store'), ['sprint' => 18])->assertUnprocessable()->assertJsonPath('error', 'Escolha uma sprint atual ou futura do cronograma.');

        $this->postJson(route('planning.sessions.store'), ['sprint' => 20])->assertOk()
            ->assertJsonPath('session.sprintName', 'Sprint 20')
            ->assertJsonPath('session.startedBy', 'Gustavo')
            ->assertJsonPath('seats.0.name', 'Gustavo')
            ->assertJsonPath('hand.items.0.Id', '901');
        $this->postJson(route('planning.sessions.store'), ['sprint' => 19])->assertUnprocessable()
            ->assertJsonPath('error', 'Já existe uma planning aberta: Sprint 20. Encerre antes de abrir outra.');
    }

    public function test_playing_a_card_puts_it_on_the_table_with_the_ai_estimate_and_the_latest_scope_read_from_monday(): void
    {
        $session = PlanningSession::factory()->create();
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['items' => [[
            'id' => '901', 'board' => ['id' => '123'], 'column_values' => [['text' => '6']],
            'updates' => [
                ['body' => '<p>Pergunta solta</p>', 'text_body' => 'Pergunta solta', 'created_at' => '2026-11-09T12:00:00Z'],
                ['body' => '<h1 class="x" onclick="alert(1)">Escopo Funcional V2</h1><p>Regra <a href="https://x">link</a></p><script>alert(1)</script><img src="x">', 'text_body' => 'Escopo Funcional V2 Regra', 'created_at' => '2026-11-08T12:00:00Z'],
                ['body' => '<h1>Escopo Funcional V1</h1>', 'text_body' => 'Escopo Funcional V1', 'created_at' => '2026-11-01T12:00:00Z'],
            ],
        ]]]])]);
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create());

        $this->postJson(route('planning.rounds.store', $session), ['item' => '901'])->assertOk()
            ->assertJsonPath('round.item.name', 'Relatório de jornada')
            ->assertJsonPath('round.status', 'reading')
            ->assertJsonPath('round.hasScope', true)
            ->assertJsonPath('round.aiEstimate', null);

        $round = PlanningRound::sole();
        $this->assertSame(6.0, $round->ai_estimate);
        $this->getJson(route('planning.rounds.scope', $round))->assertOk()
            ->assertJsonPath('title', 'Escopo Funcional V2 · publicado em 08/11/2026')
            ->assertJsonPath('html', '<h1>Escopo Funcional V2</h1><p>Regra link</p>');
    }

    public function test_only_backlog_cards_are_played_and_one_card_at_a_time(): void
    {
        $session = PlanningSession::factory()->create();
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create());

        $this->postJson(route('planning.rounds.store', $session), ['item' => '555'])->assertUnprocessable()
            ->assertJsonPath('error', 'Este card não está no Backlog (sem sprint e não iniciado).');

        PlanningRound::factory()->for($session, 'session')->create(['item_name' => 'Outro card']);
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['items' => [['id' => '901', 'board' => ['id' => '123'], 'column_values' => [['text' => '']], 'updates' => []]]]])]);
        $this->postJson(route('planning.rounds.store', $session), ['item' => '901'])->assertUnprocessable()
            ->assertJsonPath('error', 'O card Outro card ainda está na mesa. Registre a estimativa ou tire o card antes de jogar outro.');
    }

    public function test_playing_another_card_with_replace_interrupts_the_one_on_the_table_without_touching_monday(): void
    {
        $session = PlanningSession::factory()->create();
        $interrupted = PlanningRound::factory()->for($session, 'session')->voting()->create(['item_id' => '555', 'item_name' => 'Outro card']);
        PlanningVote::factory()->for($interrupted, 'round')->create(['hours' => 5]);
        Http::fake(['api.monday.com/v2' => Http::response(['data' => ['items' => [['id' => '901', 'board' => ['id' => '123'], 'column_values' => [['text' => '6']], 'updates' => []]]]])]);
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create());

        $this->postJson(route('planning.rounds.store', $session), ['item' => '901', 'replace' => true])->assertOk()
            ->assertJsonPath('round.item.name', 'Relatório de jornada')
            ->assertJsonPath('round.status', 'reading');

        $this->assertSame(PlanningStatus::Canceled, $interrupted->fresh()->status);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains((string) $request['query'], 'change_multiple_column_values'));
    }

    public function test_reestimating_brings_the_card_back_with_the_original_ai_estimate_and_replaces_the_previous_estimate(): void
    {
        $session = PlanningSession::factory()->create();
        // Já estimado nesta planning e fora do Backlog (entrou na sprint): o Tempo estimado do card já tem os 38h gravados.
        $first = PlanningRound::factory()->for($session, 'session')->create([
            'status' => PlanningStatus::Closed, 'item_id' => '777', 'item_name' => 'Integração Jimi', 'item_owner' => 'Bruno',
            'ai_estimate' => 30, 'final_estimate' => 38, 'final_source' => 'planning', 'closed_at' => now(),
        ]);
        // Monday: detalhes do card ao jogar; depois, gravar o Tempo estimado e comentar ao decidir.
        Http::fakeSequence('api.monday.com/v2')
            ->push(['data' => ['items' => [['id' => '777', 'board' => ['id' => '123'], 'column_values' => [['text' => '38']], 'updates' => []]]]])
            ->push(['data' => ['items' => [['id' => '777', 'board' => ['id' => '123', 'columns' => [['id' => 'est_col', 'title' => 'Tempo Estimado', 'type' => 'numbers', 'settings_str' => '{}']]]]]]])
            ->push(['data' => ['change_multiple_column_values' => ['id' => '777']]])
            ->push(['data' => ['items' => [['id' => '777', 'board' => ['id' => '123']]]]])
            ->push(['data' => ['create_update' => ['id' => '778']]]);
        $maestro = User::factory()->withScreens(Screen::Planning)->scrumMaster()->create(['name' => 'Gustavo']);

        $this->actingAs($maestro)->postJson(route('planning.rounds.store', $session), ['item' => '777'])->assertOk()
            ->assertJsonPath('round.item.name', 'Integração Jimi')
            ->assertJsonCount(1, 'estimated');

        $again = PlanningRound::query()->where('item_id', '777')->latest('id')->first();
        $this->assertNotSame($first->id, $again->id);
        $this->assertSame(30.0, $again->ai_estimate);
        $this->assertSame('Bruno', $again->item_owner);

        $again->update(['status' => PlanningStatus::Revealed, 'average' => 20, 'revealed_at' => now()]);
        PlanningVote::factory()->for($again, 'round')->create(['hours' => 20]);

        $this->postJson(route('planning.rounds.decide', $again), ['source' => 'planning'])->assertOk()
            ->assertJsonCount(1, 'estimated')
            ->assertJsonPath('estimated.0.finalEstimate', 20);

        $this->assertSame(PlanningStatus::Canceled, $first->fresh()->status);
        $this->assertSame(PlanningStatus::Closed, $again->fresh()->status);
    }

    public function test_cards_are_played_face_down_only_after_the_maestro_opens_the_estimate(): void
    {
        $round = PlanningRound::factory()->create(['ai_estimate' => 8]);
        $ana = User::factory()->withScreens(Screen::Planning)->estimator()->create(['name' => 'Ana']);
        $bruno = User::factory()->withScreens(Screen::Planning)->estimator()->create(['name' => 'Bruno']);

        $this->actingAs($ana)->postJson(route('planning.votes.store', $round), ['hours' => 5])->assertUnprocessable()
            ->assertJsonPath('error', 'Aguarde o Maestro Scrum abrir a estimativa.');

        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create())->postJson(route('planning.rounds.estimate', $round))->assertOk()
            ->assertJsonPath('round.status', 'voting');
        $this->actingAs($ana)->getJson(route('planning.show'));
        $this->actingAs($bruno)->getJson(route('planning.show'));
        $this->actingAs($ana)->postJson(route('planning.votes.store', $round), ['hours' => 5])->assertOk();
        $this->actingAs($ana)->postJson(route('planning.votes.store', $round), ['hours' => 6.5])->assertOk()->assertJsonPath('round.myVote', 6.5);

        $seats = collect($this->actingAs($bruno)->getJson(route('planning.show'))->assertOk()
            ->assertJsonPath('round.votes', 1)->assertJsonPath('round.estimators', 2)->assertJsonPath('round.myVote', null)->assertJsonPath('round.aiEstimate', null)
            ->json('seats'))->keyBy('name');
        $this->assertTrue($seats['Ana']['played']);
        $this->assertNull($seats['Ana']['hours']);
        $this->assertFalse($seats['Bruno']['played']);
        $this->assertSame(1, PlanningVote::count());
    }

    public function test_only_the_development_team_plays_cards_not_who_conducts_or_watches(): void
    {
        $round = PlanningRound::factory()->voting()->create();
        $conductor = $round->session->starter;
        $conductor->update(['screens' => [Screen::Planning], 'can_conduct_planning' => true, 'can_estimate_planning' => true]);
        $watcher = User::factory()->withScreens(Screen::Planning)->create(['name' => 'Peterson']);
        $developer = User::factory()->withScreens(Screen::Planning)->estimator()->create(['name' => 'Ana']);

        $this->actingAs($conductor)->postJson(route('planning.votes.store', $round), ['hours' => 5])->assertUnprocessable()
            ->assertJsonPath('error', 'Quem conduz a planning não joga carta: a estimativa é do time.');
        $this->actingAs($watcher)->postJson(route('planning.votes.store', $round), ['hours' => 5])->assertUnprocessable()
            ->assertJsonPath('error', 'Só quem estima na planning joga carta. Peça a permissão "Estima na planning".');
        $this->actingAs($watcher)->getJson(route('planning.show'))->assertOk()->assertJsonPath('canEstimate', false);

        $roles = collect($this->actingAs($developer)->getJson(route('planning.show'))->assertOk()->assertJsonPath('canEstimate', true)
            ->assertJsonPath('round.estimators', 1)->json('seats'))->pluck('role', 'name');
        $this->assertSame('watcher', $roles['Peterson']);
        $this->assertSame('estimator', $roles['Ana']);
        $this->assertSame(0, PlanningVote::count());
    }

    public function test_hours_are_typed_freely_within_the_limits(): void
    {
        $round = PlanningRound::factory()->voting()->create();
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->estimator()->create());

        $this->postJson(route('planning.votes.store', $round), ['hours' => -1])->assertUnprocessable()->assertJsonValidationErrors(['hours' => 'As horas não podem ser negativas.']);
        $this->postJson(route('planning.votes.store', $round), ['hours' => 'muito'])->assertUnprocessable()->assertJsonValidationErrors(['hours' => 'Informe as horas em número.']);
        $this->postJson(route('planning.votes.store', $round), ['hours' => 7.25])->assertOk()->assertJsonPath('round.myVote', 7.25);
    }

    public function test_who_has_no_context_votes_empty_and_zero_counts_as_empty(): void
    {
        $round = PlanningRound::factory()->voting()->create();
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->estimator()->create());

        $this->postJson(route('planning.votes.store', $round), ['hours' => null])->assertOk()->assertJsonPath('round.myVoted', true)->assertJsonPath('round.myVote', null);
        $this->postJson(route('planning.votes.store', $round), ['hours' => 0])->assertOk()->assertJsonPath('round.votes', 1)->assertJsonPath('round.myVote', null);
        $this->assertNull(PlanningVote::sole()->hours);
    }

    public function test_team_average_divides_by_who_pointed_hours_leaving_empty_votes_out(): void
    {
        $round = PlanningRound::factory()->voting()->create(['ai_estimate' => 20]);
        foreach ([8, 12, null, null] as $hours) {
            PlanningVote::factory()->for($round, 'round')->create(['hours' => $hours]);
        }
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create());

        $this->postJson(route('planning.rounds.reveal', $round))->assertOk()
            ->assertJsonPath('round.votes', 4)
            ->assertJsonPath('round.pointed', 2)
            ->assertJsonPath('round.empty', 2)
            ->assertJsonPath('round.sum', 20)
            ->assertJsonPath('round.average', 10);
    }

    public function test_without_any_hours_pointed_there_is_no_team_average_to_choose(): void
    {
        $round = PlanningRound::factory()->voting()->create(['ai_estimate' => 20]);
        PlanningVote::factory()->for($round, 'round')->create(['hours' => null]);
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create());

        $this->postJson(route('planning.rounds.reveal', $round))->assertOk()->assertJsonPath('round.average', null)->assertJsonPath('round.pointed', 0);
        $this->postJson(route('planning.rounds.decide', $round), ['source' => 'planning'])->assertUnprocessable()
            ->assertJsonPath('error', 'Ninguém do time apontou horas: use a estimativa da IA ou tire a carta da mesa.');
        Http::assertNothingSent();
    }

    public function test_reveal_turns_every_card_and_shows_the_team_average_next_to_the_ai_estimate(): void
    {
        $round = PlanningRound::factory()->voting()->create(['ai_estimate' => 8]);
        foreach ([3, 5, 8] as $hours) {
            PlanningVote::factory()->for($round, 'round')->create(['hours' => $hours]);
        }
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create());

        $response = $this->postJson(route('planning.rounds.reveal', $round))->assertOk()
            ->assertJsonPath('round.status', 'revealed')
            ->assertJsonPath('round.sum', 16)
            ->assertJsonPath('round.average', 5.33)
            ->assertJsonPath('round.aiEstimate', 8);
        $this->assertEqualsCanonicalizing([3, 5, 8], collect($response->json('seats'))->pluck('hours')->filter()->values()->all());
    }

    public function test_reveal_needs_at_least_one_card(): void
    {
        $round = PlanningRound::factory()->voting()->create();
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create());

        $this->postJson(route('planning.rounds.reveal', $round))->assertUnprocessable()->assertJsonPath('error', 'Ninguém jogou a carta ainda.');
        $this->assertSame(PlanningStatus::Voting, $round->fresh()->status);
    }

    public function test_choosing_the_team_average_writes_it_to_the_card_estimate_and_comments_the_cards(): void
    {
        $round = PlanningRound::factory()->revealed(5.33)->create(['item_id' => '901', 'ai_estimate' => 8]);
        PlanningVote::factory()->for($round, 'round')->for(User::factory()->create(['name' => 'Bruno']))->create(['hours' => 5]);
        PlanningVote::factory()->for($round, 'round')->for(User::factory()->create(['name' => 'Ana']))->create(['hours' => 3]);
        PlanningVote::factory()->for($round, 'round')->for(User::factory()->create(['name' => 'Carla']))->create(['hours' => 8]);
        PlanningVote::factory()->for($round, 'round')->for(User::factory()->create(['name' => 'Davi']))->create(['hours' => null]);
        $this->fakeMondayWrite();
        $maestro = User::factory()->withScreens(Screen::Planning)->scrumMaster()->create(['name' => 'Gustavo']);

        $this->actingAs($maestro)->postJson(route('planning.rounds.decide', $round), ['source' => 'planning', 'note' => 'O time viu reaproveitamento do bloqueio atual.'])->assertOk()
            ->assertJsonPath('round', null)
            ->assertJsonPath('estimated.0.itemId', '901')
            ->assertJsonPath('estimated.0.finalEstimate', 5.33)
            ->assertJsonPath('estimated.0.finalSource', 'planning');

        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['query'], 'change_multiple_column_values')
            && $request['variables']['item'] === '901' && json_decode($request['variables']['values'], true) === ['est_col' => '5.33']);
        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['query'], 'create_update')
            && str_contains($request['variables']['body'], 'Planning poker da Sprint 20: estimativa definida em 5,33h.')
            && str_contains($request['variables']['body'], 'Decisão do PO (Gustavo): ficou com a média do time (5,33h) em vez da estimativa da IA (8h), 2,67h abaixo.')
            && str_contains($request['variables']['body'], 'Cartas do time: Ana 3h, Bruno 5h, Carla 8h, Davi vazio (sem contexto)')
            && str_contains($request['variables']['body'], 'Média do time: 16h ÷ 3 pessoa(s) que apontaram = 5,33h (1 voto(s) vazio(s) fora da conta)')
            && str_contains($request['variables']['body'], 'O que o time discutiu: O time viu reaproveitamento do bloqueio atual.')
            && str_contains($request['variables']['body'], 'Enviado por Gustavo'));
        $this->assertSame('O time viu reaproveitamento do bloqueio atual.', $round->fresh()->decision_note);
        $this->assertSame(PlanningStatus::Closed, $round->fresh()->status);
        $snapshots = app(MondaySnapshotService::class);
        $snapshots->latest(MondayConnection::current(), 3600);
        $this->assertTrue($snapshots->stale);
    }

    public function test_keeping_the_ai_estimate_writes_the_ai_hours_to_the_card(): void
    {
        $round = PlanningRound::factory()->revealed(5)->create(['item_id' => '901', 'ai_estimate' => 8]);
        PlanningVote::factory()->for($round, 'round')->create(['hours' => 5]);
        $this->fakeMondayWrite();

        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create(['name' => 'Gustavo']))
            ->postJson(route('planning.rounds.decide', $round), ['source' => 'ai'])->assertOk()->assertJsonPath('estimated.0.finalEstimate', 8);

        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['query'], 'change_multiple_column_values')
            && json_decode($request['variables']['values'], true) === ['est_col' => '8']);
        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['query'], 'create_update')
            && str_contains($request['variables']['body'], 'Decisão do PO (Gustavo): manteve a estimativa da IA (8h) em vez da média do time (5h), 3h acima.')
            && ! str_contains($request['variables']['body'], 'O que o time discutiu'));
    }

    public function test_ai_estimate_cannot_be_kept_when_the_card_has_none(): void
    {
        $round = PlanningRound::factory()->withoutAiEstimate()->revealed(5)->create();
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create());

        $this->postJson(route('planning.rounds.decide', $round), ['source' => 'ai'])->assertUnprocessable()
            ->assertJsonPath('error', 'O card não tem estimativa da IA: use a média do time.');
        Http::assertNothingSent();
    }

    public function test_card_stays_revealed_on_the_table_when_monday_refuses_the_estimate(): void
    {
        $round = PlanningRound::factory()->revealed(5)->create(['item_id' => '901']);
        Http::fake(['api.monday.com/v2' => Http::response(['errors' => [['message' => 'Sem permissão']]])]);

        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create())
            ->postJson(route('planning.rounds.decide', $round), ['source' => 'planning'])->assertUnprocessable();

        $this->assertSame(PlanningStatus::Revealed, $round->fresh()->status);
        $this->assertNull($round->fresh()->final_estimate);
    }

    public function test_closing_the_table_takes_the_open_card_out_without_touching_monday(): void
    {
        $round = PlanningRound::factory()->voting()->create();
        $this->actingAs(User::factory()->withScreens(Screen::Planning)->scrumMaster()->create());

        $this->postJson(route('planning.sessions.close', $round->session), ['goal' => 'Fechar a sprint.'])->assertOk()->assertJsonPath('session', null);

        $this->assertSame(PlanningStatus::Canceled, $round->fresh()->status);
        $this->assertSame(PlanningSession::CLOSED, $round->session->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_seats_show_who_has_the_table_open_recently(): void
    {
        $session = PlanningSession::factory()->create();
        $ana = User::factory()->withScreens(Screen::Planning)->create(['name' => 'Ana']);
        $this->actingAs($ana)->getJson(route('planning.show'))->assertOk();

        $this->travel(PlanningService::PRESENCE_SECONDS + 5)->seconds();
        $bruno = User::factory()->withScreens(Screen::Planning)->create(['name' => 'Bruno']);
        $this->actingAs($bruno)->getJson(route('planning.show'))->assertOk()->assertJsonPath('seats', [
            ['id' => $bruno->id, 'name' => 'Bruno', 'isMe' => true, 'online' => true, 'role' => 'watcher', 'played' => false, 'hours' => null],
        ]);
        $this->assertSame(2, $session->participants()->count());
    }

    public function test_team_load_adds_the_sprint_cards_and_the_cards_estimated_in_this_planning_against_each_capacity(): void
    {
        $connection = MondayConnection::current();
        $connection->capacity_overrides = ['20|Bruno' => 40 * 60];
        $connection->metric_settings = ['capacityHours' => 80, 'excludedPeople' => ['Gestor']];
        $connection->save();
        $snapshot = Cache::get(MondaySnapshotService::CACHE_KEY);
        $snapshot['rows'] = [
            ['Id' => '30', 'Nome' => 'Já na sprint', 'Status' => 'Pronto para começar', 'Responsavel' => 'Ana', 'Sprint' => 20, 'EstH' => 30.0],
            ['Id' => '31', 'Nome' => 'Em dupla', 'Status' => 'Pronto para começar', 'Responsavel' => 'Ana, Bruno', 'Sprint' => 20, 'EstH' => 10.0],
            ['Id' => '32', 'Nome' => 'Cancelado', 'Status' => 'Cancelado', 'Responsavel' => 'Ana', 'Sprint' => 20, 'EstH' => 50.0],
            ['Id' => '33', 'Nome' => 'Outra sprint', 'Status' => 'Implementado', 'Responsavel' => 'Ana', 'Sprint' => 19, 'EstH' => 99.0],
            ['Id' => '34', 'Nome' => 'Do gestor', 'Status' => 'Backlog', 'Responsavel' => 'Gestor', 'Sprint' => 20, 'EstH' => 9.0],
        ];
        Cache::put(MondaySnapshotService::CACHE_KEY, $snapshot, 3600);
        $session = PlanningSession::factory()->create();
        PlanningRound::factory()->for($session, 'session')->create(['status' => PlanningStatus::Closed, 'item_id' => '901', 'item_owner' => 'Bruno', 'final_estimate' => 38, 'final_source' => 'planning']);
        PlanningRound::factory()->for($session, 'session')->create(['status' => PlanningStatus::Closed, 'item_id' => '30', 'item_owner' => 'Ana', 'final_estimate' => 30, 'final_source' => 'planning']);

        $response = $this->actingAs(User::factory()->withScreens(Screen::Planning)->create())->getJson(route('planning.show'))->assertOk();
        $load = collect($response->json('load'))->keyBy('name');

        $this->assertSame(['Bruno', 'Ana'], $load->keys()->all());
        $this->assertEquals(['name' => 'Bruno', 'team' => 'fullstack', 'inSprint' => 5, 'planned' => 38, 'support' => 0, 'total' => 43, 'capacity' => 40, 'percent' => 108], $load['Bruno']);
        $this->assertEquals(['name' => 'Ana', 'team' => 'fullstack', 'inSprint' => 35, 'planned' => 0, 'support' => 0, 'total' => 35, 'capacity' => 80, 'percent' => 44], $load['Ana']);
        // Sem times classificados, a capacidade Full stack não tem desconto do Bombeiro.
        $this->assertEquals(0, $response->json('reserveHours'));
    }

    public function test_with_teams_classified_the_load_has_only_their_people_with_the_capacity_inherited_from_the_last_saved_sprint(): void
    {
        $connection = MondayConnection::current();
        $connection->capacity_overrides = ['18|Carla' => 40 * 60, '21|Carla' => 10 * 60];
        $connection->metric_settings = ['capacityHours' => 80, 'team' => [
            ['id' => '1', 'name' => 'Ana', 'group' => 'fullstack'],
            ['id' => '2', 'name' => 'Carla', 'group' => 'projects'],
        ]];
        $connection->save();
        $snapshot = Cache::get(MondaySnapshotService::CACHE_KEY);
        $snapshot['rows'] = [
            // Mesma pessoa escrita de outro jeito no card: conta uma vez só, com o nome classificado.
            ['Id' => '30', 'Nome' => 'Da Ana', 'Status' => 'Backlog', 'Responsavel' => 'ANA', 'Sprint' => 20, 'EstH' => 30.0],
            ['Id' => '31', 'Nome' => 'Do QA', 'Status' => 'Backlog', 'Responsavel' => 'QA', 'Sprint' => 20, 'EstH' => 9.0],
            ['Id' => '32', 'Nome' => 'Sustentação', 'Status' => 'Backlog', 'Tipo' => ' Suporte ', 'Responsavel' => 'Ana', 'Sprint' => 20, 'EstH' => 6.0],
        ];
        Cache::put(MondaySnapshotService::CACHE_KEY, $snapshot, 3600);
        $session = PlanningSession::factory()->create();
        $connection->forecast_settings = ['supportReserves' => [(string) $session->sprint => 50 * 60]];
        $connection->save();

        $response = $this->actingAs(User::factory()->withScreens(Screen::Planning)->create())->getJson(route('planning.show'))->assertOk();
        $load = collect($response->json('load'))->keyBy('name');

        $this->assertSame(['Ana', 'Carla'], $load->keys()->all());
        // O card de Suporte entra na carga da Ana e, à parte, em "support", que conta contra a reserva do Bombeiro.
        $this->assertEquals(36, $load['Ana']['inSprint']);
        $this->assertEquals(6, $load['Ana']['support']);
        $this->assertEquals(['name' => 'Carla', 'team' => 'projects', 'inSprint' => 0, 'planned' => 0, 'support' => 0, 'total' => 0, 'capacity' => 40, 'percent' => 0], $load['Carla']);
        $this->assertEquals(50, $response->json('reserveHours'));
    }

    public function test_backlog_of_the_snapshot_has_only_cards_without_sprint_not_started_and_not_support(): void
    {
        $item = fn (string $id, string $status, string $sprint, string $type): array => ['id' => $id, 'name' => "Card {$id}", 'url' => '', 'column_values' => [
            ['id' => 'task_status', 'text' => $status, 'type' => 'status'],
            ['id' => 'task_sprint', 'text' => $sprint, 'type' => 'board_relation', 'display_value' => $sprint],
            ['id' => 'task_type', 'text' => $type, 'type' => 'status'],
            ['id' => 'est_col', 'text' => '5', 'type' => 'numbers'],
        ]];

        $converted = app(MondayService::class)->convertItems([
            $item('1', 'Pronto para começar', '', 'Funcionalidade'),
            $item('2', 'Em progresso', '', 'Funcionalidade'),
            $item('3', 'Pronto para começar', 'Sprint 19', 'Funcionalidade'),
            $item('4', 'Backlog', '', 'Suporte'),
        ], MondayConnection::current()->column_map);

        $this->assertSame(['1'], array_column($converted['backlog'], 'Id'));
        $this->assertSame(5.0, $converted['backlog'][0]['EstH']);
    }

    public function test_maestro_scrum_permission_is_set_in_the_user_registration(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Users)->create());

        $this->postJson('/api/users', [
            'name' => 'Paula', 'email' => 'paula@yuv.com.br', 'password' => 'senha-segura', 'screens' => ['planning'], 'can_conduct_planning' => true, 'can_estimate_planning' => true,
        ])->assertCreated()->assertJsonPath('user.canConductPlanning', true)->assertJsonPath('user.canEstimatePlanning', true);

        $paula = User::where('email', 'paula@yuv.com.br')->sole();
        $this->assertTrue($paula->canConductPlanning());
        $this->assertTrue($paula->canEstimatePlanning());
    }

    /** Respostas do Monday para gravar o Tempo estimado e publicar o comentário do card 901. */
    private function fakeMondayWrite(): void
    {
        Http::fakeSequence('api.monday.com/v2')
            ->push(['data' => ['items' => [['id' => '901', 'board' => ['id' => '123', 'columns' => [['id' => 'est_col', 'title' => 'Tempo Estimado', 'type' => 'numbers', 'settings_str' => '{}']]]]]]])
            ->push(['data' => ['change_multiple_column_values' => ['id' => '901']]])
            ->push(['data' => ['items' => [['id' => '901', 'board' => ['id' => '123']]]]])
            ->push(['data' => ['create_update' => ['id' => '777']]]);
    }
}
