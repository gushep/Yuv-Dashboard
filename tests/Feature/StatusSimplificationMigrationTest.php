<?php

namespace Tests\Feature;

use App\Models\BoardAutomation;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskEvent;
use App\Models\TaskFieldOption;
use App\Models\TaskSavedView;
use App\Models\TaskViewDraft;
use App\Models\User;
use App\Services\StatusSimplification;
use App\Support\TaskStatuses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class StatusSimplificationMigrationTest extends TestCase
{
    use RefreshDatabase;

    private Sprint $sprint;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-17 09:00:00');
        $this->sprint = Sprint::factory()->create();
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_17_100000_simplify_task_statuses.php');
    }

    private function migrate(): void
    {
        $this->migration()->up();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function task(string $status, array $attributes = [], bool $inSprint = false): Task
    {
        $task = Task::factory()->createQuietly(['status' => $status, ...$attributes]);
        if ($inSprint) {
            $task->sprints()->attach($this->sprint);
        }

        return $task;
    }

    public function test_direct_mapping_and_conditional_rules(): void
    {
        $validated = $this->task('Validado');
        $this->task('Concluído', ['demand_id' => $validated->id]);
        $deployWithHistory = $this->task('Aguardando Deploy');
        TaskEvent::factory()->create(['task_id' => $deployWithHistory->id, 'from_value' => 'Implementado', 'to_value' => 'Implementado', 'source' => 'import']);
        $expected = [
            [$this->task('Implementado'), 'Concluído'],
            [$this->task('Em progresso'), 'Em andamento'],
            [$this->task('QA - Reprovado'), 'Em andamento'],
            [$this->task('Necessita Informações'), 'Aguardando informações'],
            [$this->task('Descontinuado'), 'Cancelado'],
            [$this->task('Próx. Sprint', inSprint: true), 'A fazer'],
            [$this->task('Próx. Sprint', ['completed_on' => '2026-07-10'], inSprint: true), 'Concluído'],
            [$this->task('Próx. Sprint'), 'Backlog'],
            [$this->task('Backlog', inSprint: true), 'A fazer'],
            [$this->task('Pronto para começar'), 'Backlog'],
            [$this->task('Pronto para começar', inSprint: true), 'A fazer'],
            [$validated, 'Priorizado'],
            [$this->task('Validado'), 'Roadmap'],
            [$this->task('Validado', inSprint: true), 'A fazer'],
            [$this->task('Aguardando Deploy', ['completed_on' => '2026-03-16']), 'Concluído'],
            [$deployWithHistory, 'Concluído'],
            [$this->task('Aguardando Deploy'), 'Em QA'],
            [$this->task('QA - Aprovado'), 'Em QA'],
            [$this->task('CR - Aguardando'), 'Em QA'],
            [$this->task('Mockup Pendente'), 'Priorizado'],
            [$this->task('Escopo Tecnico'), 'Priorizado'],
            [$this->task('Ag. Validação'), 'Em análise'],
            [$this->task('Aguardando Validação'), 'Em análise'],
            [$this->task('Dependencia externa'), 'Bloqueado'],
            [$this->task('Adicionado no backlog'), 'Concluído'],
            [$this->task('Adicionado ao Backlog'), 'Concluído'],
            [$this->task('Necessita Informações', inSprint: true), 'A fazer'],
            [$this->task('Novo'), 'Novo'],
        ];

        $this->migrate();

        foreach ($expected as [$task, $status]) {
            $this->assertSame($status, $task->fresh()->status, "Task {$task->name}");
        }
        $this->assertSame(0, Task::query()->whereHas('sprints')->whereNotIn('status', TaskStatuses::SPRINT)->count());
        $this->assertSame(6, DB::table('sprint_task')->count(), 'Os cards em sprint continuam na sprint.');
        $this->assertSame(StatusSimplification::RULE_SPRINT, DB::table(StatusSimplification::TASK_BACKUP)->where('task_id', $expected[5][0]->id)->value('rule'));
    }

    public function test_statuses_missing_from_the_old_names_are_mapped_by_option_id(): void
    {
        $labels = [
            73 => 'Pronto p/ Começar', 77 => 'Pausado', 82 => 'Extendido p/ Próx. Sprint',
            91 => 'Necessita Refinamento', 96 => 'Adicionar Mockup', 120 => 'Em Fase de Testes',
        ];
        foreach ($labels as $id => $label) {
            TaskFieldOption::factory()->create(['id' => $id, 'label' => $label]);
        }
        $expected = [
            [$this->task($labels[73]), 'Backlog'],
            [$this->task($labels[73], inSprint: true), 'A fazer'],
            [$this->task($labels[77]), 'Bloqueado'],
            [$this->task($labels[77], inSprint: true), 'Bloqueado'],
            [$this->task($labels[82]), 'Backlog'],
            [$this->task($labels[82], inSprint: true), 'A fazer'],
            [$this->task($labels[82], ['completed_on' => '2026-07-10'], inSprint: true), 'Concluído'],
            [$this->task($labels[91]), 'Priorizado'],
            [$this->task($labels[91], inSprint: true), 'A fazer'],
            [$this->task($labels[96]), 'Priorizado'],
            [$this->task($labels[96], inSprint: true), 'A fazer'],
            [$this->task($labels[120]), 'Em QA'],
            [$this->task($labels[120], inSprint: true), 'Em QA'],
        ];

        $this->migrate();

        foreach ($expected as [$task, $status]) {
            $this->assertSame($status, $task->fresh()->status, "Task {$task->name}");
        }
    }

    public function test_the_option_id_decides_whatever_the_label_was_renamed_to(): void
    {
        TaskFieldOption::factory()->create(['id' => 80, 'label' => 'Geladeira']);
        TaskFieldOption::factory()->create(['id' => 83, 'label' => 'Na fila do deploy']);
        TaskFieldOption::factory()->create(['id' => 85, 'label' => 'Voltou do teste']);
        $deprioritized = $this->task('Geladeira', inSprint: true);
        $delivered = $this->task('Na fila do deploy', ['completed_on' => '2026-03-16']);
        $pending = $this->task('Na fila do deploy');
        $rework = BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['Voltou do teste'], 'on_create' => false])->create();
        $view = TaskSavedView::factory()->create(['config' => ['filter' => ['conjunction' => 'and', 'rules' => [['column' => 'status', 'operator' => 'is', 'value' => ['Voltou do teste']]]]]]);

        $this->migrate();

        $this->assertSame(['Roadmap', 'Concluído', 'Em QA'], [$deprioritized->fresh()->status, $delivered->fresh()->status, $pending->fresh()->status]);
        $this->assertSame(0, $deprioritized->sprints()->count());
        $this->assertSame(['type' => 'field_changed', 'field' => 'status', 'from' => 'Em QA', 'to' => 'Em andamento', 'on_create' => false], $rework->fresh()->trigger);
        $this->assertSame(['Em andamento'], $view->fresh()->config['filter']['rules'][0]['value']);
    }

    public function test_archived_and_trashed_tasks_get_one_migration_event_without_touching_dates_or_side_effects(): void
    {
        $archived = $this->task('QA - Testes', ['archived_at' => '2026-10-01 10:00:00', 'starts_on' => '2026-09-01']);
        $trashed = $this->task('Parado');
        $trashed->delete();
        $done = $this->task('Implementado', ['completed_on' => '2026-11-30']);
        $untouched = $this->task('Concluído');
        $updatedAt = Task::withTrashed()->pluck('updated_at', 'id')->map(fn ($value): string => (string) $value)->all();
        $events = TaskEvent::query()->count();

        $this->migrate();
        $this->migrate();

        $this->assertSame('Em QA', $archived->fresh()->status);
        $this->assertSame('Bloqueado', Task::withTrashed()->find($trashed->id)->status);
        $this->assertSame('Concluído', $done->fresh()->status);
        $this->assertSame(['2026-09-01', '2026-11-30'], [$archived->fresh()->starts_on->toDateString(), $done->fresh()->completed_on->toDateString()]);
        $this->assertNull($archived->fresh()->completed_on);
        $this->assertSame($updatedAt, Task::withTrashed()->pluck('updated_at', 'id')->map(fn ($value): string => (string) $value)->all());
        $migrationEvents = TaskEvent::query()->where('source', StatusSimplification::SOURCE)->orderBy('task_id')->get();
        $this->assertSame($events + 3, TaskEvent::query()->count());
        $this->assertSame([[$archived->id, 'QA - Testes', 'Em QA'], [$trashed->id, 'Parado', 'Bloqueado'], [$done->id, 'Implementado', 'Concluído']],
            $migrationEvents->map(fn (TaskEvent $event): array => [$event->task_id, $event->from_value, $event->to_value])->all());
        $this->assertSame([null], $migrationEvents->pluck('user_id')->unique()->values()->all());
        $this->assertSame(['status'], $migrationEvents->pluck('field')->unique()->values()->all());
        $this->assertCount(1, $migrationEvents->pluck('occurred_at')->unique());
        $this->assertSame(0, $untouched->events()->count());
        $this->assertDatabaseCount('task_automation_runs', 0);
        $this->assertDatabaseCount('task_mirror_changes', 0);
        $this->assertDatabaseCount(StatusSimplification::TASK_BACKUP, 3);
    }

    public function test_deprioritized_task_goes_to_roadmap_and_leaves_the_sprint(): void
    {
        $other = Sprint::factory()->create();
        $task = $this->task('Despriorizado', inSprint: true);
        $task->sprints()->attach($other);

        $this->migrate();

        $this->assertSame('Roadmap', $task->fresh()->status);
        $this->assertSame([], $task->sprints()->pluck('sprints.id')->all());
        $event = $task->events()->where('field', 'sprints')->sole();
        $ids = collect([$this->sprint->id, $other->id])->sort()->values()->all();
        $this->assertSame([$ids, [], StatusSimplification::SOURCE], [$event->from_value, $event->to_value, $event->source]);
    }

    public function test_status_catalog_keeps_the_twelve_official_options_and_archives_the_old_ones(): void
    {
        $novo = TaskFieldOption::factory()->create(['label' => 'Novo', 'color' => '#000000', 'position' => 9]);
        $implemented = TaskFieldOption::factory()->create(['label' => 'Implementado', 'position' => 0]);
        $blocked = TaskFieldOption::factory()->create(['label' => 'Bloqueado', 'archived_at' => now()->subDay()]);

        $this->migrate();
        $this->migrate();

        $active = TaskFieldOption::query()->global()->where('field', 'status')->whereNull('archived_at')->orderBy('position')->get();
        $this->assertSame(TaskStatuses::OFFICIAL, $active->pluck('label')->all());
        $this->assertSame(range(0, 11), $active->pluck('position')->all());
        $this->assertSame(array_values(TaskStatuses::COLORS), $active->pluck('color')->all());
        $this->assertSame([$novo->id, $blocked->id], [$active->firstWhere('label', 'Novo')->id, $active->firstWhere('label', 'Bloqueado')->id]);
        $this->assertNotNull($implemented->fresh()->archived_at, 'A opção antiga é arquivada, não apagada.');
    }

    public function test_automations_are_remapped_chained_ones_turned_off_and_rework_triggers_from_qa_to_in_progress(): void
    {
        $chained = BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['QA - Aprovado'], 'on_create' => false])
            ->doing([['type' => 'set_field', 'field' => 'status', 'value' => 'CR - Aguardando']])->create();
        $deploy = BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['CR - Aprovado'], 'on_create' => false])
            ->doing([['type' => 'set_field', 'field' => 'status', 'value' => 'Aguardando Deploy']])->create();
        $rework = BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['QA - Reprovado'], 'on_create' => false])
            ->doing([['type' => 'set_field', 'field' => 'rework', 'value' => true]])->create();
        $dates = BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['Em progresso', 'Em andamento', 'Fazendo'], 'on_create' => true])
            ->state(['conditions' => [['field' => 'status', 'operator' => 'not_equals', 'value' => 'Implementado']]])
            ->doing([['type' => 'set_field', 'field' => 'starts_on', 'value' => '@today']])->create();

        $this->migrate();
        $this->migrate();

        $this->assertSame([false, false, true, true], [$chained->fresh()->enabled, $deploy->fresh()->enabled, $rework->fresh()->enabled, $dates->fresh()->enabled]);
        $this->assertSame('Em QA', $chained->fresh()->actions[0]['value']);
        $this->assertSame(['type' => 'field_changed', 'field' => 'status', 'from' => 'Em QA', 'to' => 'Em andamento', 'on_create' => false], $rework->fresh()->trigger);
        $this->assertSame(['Em andamento'], $dates->fresh()->trigger['to']);
        $this->assertSame('Concluído', $dates->fresh()->conditions[0]['value']);

        $task = Task::factory()->create(['status' => 'Em QA', 'rework' => false]);
        $task->update(['status' => 'Em andamento']);
        $this->assertTrue($task->fresh()->rework);
    }

    public function test_personal_views_and_drafts_are_remapped_and_default_views_are_left_alone(): void
    {
        $rules = [
            ['column' => 'status', 'operator' => 'is', 'value' => ['Implementado', 'Concluído', 'Status inventado']],
            ['conjunction' => 'or', 'rules' => [['column' => 'status', 'operator' => 'is_not', 'value' => ['Aguardando Deploy', 'QA - Testes']]]],
            ['column' => 'status', 'operator' => 'is', 'value' => ['Status inventado']],
            ['column' => 'priority', 'operator' => 'is', 'value' => ['Alta']],
        ];
        $personal = TaskSavedView::factory()->create(['config' => ['filter' => ['conjunction' => 'and', 'rules' => $rules]]]);
        $shared = TaskSavedView::factory()->shared()->create(['config' => ['filter' => ['conjunction' => 'and', 'rules' => $rules]]]);
        $draft = TaskViewDraft::factory()->create(['config' => ['filter' => ['conjunction' => 'and', 'rules' => [['column' => 'status', 'operator' => 'is', 'value' => ['Em progresso', 'QA - Reprovado']]]]]]);

        $this->migrate();
        $this->migrate();

        $this->assertSame([
            ['column' => 'status', 'operator' => 'is', 'value' => ['Concluído']],
            ['conjunction' => 'or', 'rules' => [['column' => 'status', 'operator' => 'is_not', 'value' => ['Em QA']]]],
            ['column' => 'priority', 'operator' => 'is', 'value' => ['Alta']],
        ], $personal->fresh()->config['filter']['rules']);
        $this->assertSame($rules, $shared->fresh()->config['filter']['rules']);
        $this->assertSame([['column' => 'status', 'operator' => 'is', 'value' => ['Em andamento']]], $draft->fresh()->config['filter']['rules']);
    }

    public function test_down_restores_everything_except_tasks_changed_afterwards(): void
    {
        $implemented = $this->task('Implementado');
        $qa = $this->task('QA - Testes');
        $deprioritized = $this->task('Despriorizado', inSprint: true);
        $option = TaskFieldOption::factory()->create(['label' => 'Implementado']);
        $rule = BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['QA - Aprovado'], 'on_create' => false])->create();
        $view = TaskSavedView::factory()->create(['config' => ['filter' => ['conjunction' => 'and', 'rules' => [['column' => 'status', 'operator' => 'is', 'value' => ['Implementado']]]]]]);
        $events = TaskEvent::query()->count();

        $this->migrate();
        DB::table('tasks')->where('id', $qa->id)->update(['status' => 'Concluído']);
        $this->migration()->down();
        $this->migration()->down();

        $this->assertSame(['Implementado', 'Concluído', 'Despriorizado'], [$implemented->fresh()->status, $qa->fresh()->status, $deprioritized->fresh()->status]);
        $this->assertSame([$this->sprint->id], $deprioritized->sprints()->pluck('sprints.id')->all());
        $this->assertSame($events, TaskEvent::query()->count());
        $this->assertNull($option->fresh()->archived_at);
        $this->assertSame(['QA - Aprovado'], $rule->fresh()->trigger['to']);
        $this->assertTrue($rule->fresh()->enabled);
        $this->assertSame(['Implementado'], $view->fresh()->config['filter']['rules'][0]['value']);
        $this->assertTrue(Schema::hasTable(StatusSimplification::TASK_BACKUP) && Schema::hasTable(StatusSimplification::CONFIG_BACKUP));
        $this->assertSame(0, TaskFieldOption::query()->where('label', 'Em análise')->whereNull('archived_at')->count());
    }

    public function test_rollback_preserves_changes_made_after_migration_and_other_migration_events(): void
    {
        $task = $this->task('Implementado');
        $view = TaskSavedView::factory()->create(['config' => ['filter' => ['rules' => [['column' => 'status', 'operator' => 'is', 'value' => ['Implementado']]]]]]);
        $foreign = TaskEvent::factory()->create(['task_id' => $task->id, 'source' => 'migration']);
        $this->migrate();
        TaskEvent::factory()->create(['task_id' => $task->id, 'field' => 'status', 'from_value' => 'Em QA', 'to_value' => 'Concluído', 'source' => 'metrics']);
        $view->update(['config' => ['columns' => ['name']]]);

        $this->migration()->down();

        $this->assertSame('Concluído', $task->fresh()->status);
        $this->assertSame(['columns' => ['name']], $view->fresh()->config);
        $this->assertDatabaseHas('task_events', ['id' => $foreign->id]);
    }

    public function test_apply_rollback_apply_keeps_original_data_and_one_current_event(): void
    {
        $task = $this->task('Implementado');
        $this->migrate();
        $this->migration()->down();
        $this->assertSame('Implementado', $task->fresh()->status);
        $this->migrate();
        $this->assertSame('Concluído', $task->fresh()->status);
        $this->assertSame(1, $task->events()->where('source', 'migration')->count());
        $this->migration()->down();
        $this->assertSame('Implementado', $task->fresh()->status);
    }

    public function test_unknown_sprint_status_blocks_migration_before_any_data_changes(): void
    {
        $known = $this->task('Implementado');
        $unknown = $this->task('Status inventado', inSprint: true);
        try {
            $this->migrate();
            $this->fail('Unknown sprint status must require review.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString((string) $unknown->id, $exception->getMessage());
        }
        $this->assertSame('Implementado', $known->fresh()->status);
        $this->assertSame('Status inventado', $unknown->fresh()->status);
        $this->assertDatabaseCount(StatusSimplification::TASK_BACKUP, 0);
    }

    public function test_empty_sprint_status_blocks_migration(): void
    {
        $this->task('', inSprint: true);
        $this->expectException(\RuntimeException::class);
        $this->migrate();
    }

    public function test_simulation_does_not_change_tasks_or_create_backups(): void
    {
        $task = $this->task('Implementado');
        $before = DB::table(StatusSimplification::TASK_BACKUP)->count();
        $events = TaskEvent::query()->count();
        $this->artisan('metrics:status-simulation', ['--all' => true])->assertSuccessful();
        $this->assertSame('Implementado', $task->fresh()->status);
        $this->assertDatabaseCount(StatusSimplification::TASK_BACKUP, $before);
        $this->assertDatabaseCount('task_events', $events);
    }

    public function test_simulation_reports_unknown_sprint_status_as_failure_without_writing(): void
    {
        $task = $this->task('Status inventado', inSprint: true);
        $this->artisan('metrics:status-simulation')->assertFailed();
        $this->assertSame('Status inventado', $task->fresh()->status);
    }

    public function test_rollback_preserves_later_automation_changes(): void
    {
        $rule = BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['QA - Aprovado'], 'on_create' => false])->create();
        $this->migrate();
        $rule->refresh()->update(['conditions' => [['field' => 'type', 'operator' => 'equals', 'value' => 'Bug']]]);
        $this->migration()->down();
        $this->assertSame('Bug', $rule->fresh()->conditions[0]['value']);
        $this->assertSame(['Em QA'], $rule->fresh()->trigger['to']);
    }

    public function test_both_migrations_apply_rollback_and_reapply_preserving_tasks_history_views_drafts_and_preferences(): void
    {
        $viewsMigration = require database_path('migrations/2026_12_17_110000_set_six_default_task_views.php');
        $viewsMigration->down();
        $this->migration()->down();
        $user = User::factory()->create();
        $task = $this->task('Implementado', ['starts_on' => '2026-11-01', 'completed_on' => '2026-11-06']);
        $history = TaskEvent::factory()->create(['task_id' => $task->id, 'field' => 'status', 'from_value' => 'QA - Testes', 'to_value' => 'Implementado', 'source' => 'import']);
        $historyBefore = $history->fresh()->getRawOriginal();
        $datesBefore = array_intersect_key($task->fresh()->getRawOriginal(), array_flip(['starts_on', 'completed_on', 'updated_at']));
        $config = ['filter' => ['conjunction' => 'and', 'rules' => [['column' => 'status', 'operator' => 'is', 'value' => ['Implementado']]]], 'columnWidths' => ['name' => 411]];
        $personal = TaskSavedView::factory()->create(['user_id' => $user->id, 'config' => $config]);
        $extra = TaskSavedView::factory()->create(['user_id' => null, 'shared' => true, 'name' => 'Extra para ciclo conjunto', 'config' => $config]);
        $timestamp = '2026-12-01 10:00:00';
        $preference = ['user_id' => $user->id, 'default_view_id' => $extra->id, 'last_view_id' => $extra->id, 'created_at' => $timestamp, 'updated_at' => $timestamp];
        DB::table('task_view_preferences')->insert($preference);
        $draft = TaskViewDraft::factory()->create(['user_id' => $user->id, 'task_saved_view_id' => $extra->id, 'config' => $config]);
        $draftBefore = $draft->fresh()->getRawOriginal();
        $sharedBefore = DB::table('task_saved_views')->where('shared', true)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();

        foreach ([1, 2] as $cycle) {
            $this->migrate();
            $viewsMigration->up();

            $this->assertSame(TaskStatuses::DONE, $task->fresh()->status);
            $this->assertSame([TaskStatuses::DONE], $personal->fresh()->config['filter']['rules'][0]['value']);
            $this->assertSame(6, TaskSavedView::query()->where('shared', true)->count());
            $this->assertDatabaseMissing('task_saved_views', ['id' => $extra->id]);
            $this->assertDatabaseMissing('task_view_drafts', ['id' => $draft->id]);
            $this->assertDatabaseHas('task_view_preferences', ['user_id' => $user->id, 'default_view_id' => null, 'last_view_id' => null]);
            $this->assertSame(1, $task->events()->where('source', StatusSimplification::SOURCE)->count());
            $this->assertSame($historyBefore, $history->fresh()->getRawOriginal());
            $this->assertSame($datesBefore, array_intersect_key($task->fresh()->getRawOriginal(), $datesBefore));

            $viewsMigration->down();
            $this->migration()->down();

            $this->assertSame('Implementado', $task->fresh()->status);
            $this->assertSame($config, $personal->fresh()->config);
            $this->assertSame($sharedBefore, DB::table('task_saved_views')->where('shared', true)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all());
            $this->assertSame($draftBefore, TaskViewDraft::query()->findOrFail($draft->id)->getRawOriginal());
            $this->assertDatabaseHas('task_view_preferences', $preference);
            $this->assertSame(0, $task->events()->where('source', StatusSimplification::SOURCE)->count());
            $this->assertSame($historyBefore, $history->fresh()->getRawOriginal());
            $this->assertSame($datesBefore, array_intersect_key($task->fresh()->getRawOriginal(), $datesBefore));
        }
    }

    public function test_rollback_restores_original_option_and_automation_timestamps(): void
    {
        $timestamp = '2026-11-01 10:15:00';
        $option = TaskFieldOption::factory()->create(['label' => 'Implementado', 'updated_at' => $timestamp]);
        $automation = BoardAutomation::factory()->triggeredBy(['type' => 'status_changed', 'to' => ['QA - Aprovado'], 'on_create' => false])->create(['updated_at' => $timestamp]);
        $optionIdsBefore = TaskFieldOption::query()->pluck('id')->all();
        $optionBefore = $option->fresh()->getRawOriginal();
        $automationBefore = $automation->fresh()->getRawOriginal();
        $this->migrate();
        $this->migration()->down();
        $createdOptions = TaskFieldOption::query()->whereNotIn('id', $optionIdsBefore)->get();
        $this->assertNotEmpty($createdOptions);
        $this->assertSame($createdOptions->count(), $createdOptions->whereNotNull('archived_at')->count());
        $this->assertSame($optionBefore, $option->fresh()->getRawOriginal());
        $this->assertSame($automationBefore, $automation->fresh()->getRawOriginal());
    }

    public function test_rollback_compares_json_object_keys_without_order_but_preserves_changed_lists_and_types(): void
    {
        $config = ['filter' => ['rules' => [['column' => 'status', 'operator' => 'is', 'value' => ['Implementado']]]], 'columnWidths' => ['name' => 411], 'columnOrder' => ['name', 'status']];
        $view = TaskSavedView::factory()->create(['config' => $config]);
        $reordered = TaskSavedView::factory()->create(['config' => $config]);
        $typed = TaskSavedView::factory()->create(['config' => $config]);
        $this->migrate();
        $backup = DB::table(StatusSimplification::CONFIG_BACKUP)->where('table_name', 'task_saved_views')->where('row_id', $view->id)->first();
        $snapshot = json_decode($backup->new_json, true);
        $snapshot['filter']['rules'][0] = array_reverse($snapshot['filter']['rules'][0], true);
        DB::table(StatusSimplification::CONFIG_BACKUP)->where('id', $backup->id)->update(['new_json' => json_encode(array_reverse($snapshot, true))]);
        $reorderedConfig = $reordered->fresh()->config;
        $reorderedConfig['columnOrder'] = ['status', 'name'];
        $reordered->update(['config' => $reorderedConfig]);
        $typedConfig = $typed->fresh()->config;
        $typedConfig['columnWidths']['name'] = '411';
        $typed->update(['config' => $typedConfig]);

        $this->migration()->down();

        $this->assertSame($config, $view->fresh()->config);
        $this->assertSame($reorderedConfig, $reordered->fresh()->config);
        $this->assertSame($typedConfig, $typed->fresh()->config);
    }
}
