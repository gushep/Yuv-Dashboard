<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GlobalTaskFieldOptionsTest extends TestCase
{
    use RefreshDatabase;

    private function option(string $field, ?string $board, string $label, ?string $color = null, int $position = 0): void
    {
        DB::table('task_field_options')->insert(['field' => $field, 'board' => $board, 'label' => $label, 'color' => $color, 'position' => $position, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_15_140000_make_task_field_options_global.php'))->up();
    }

    /** @return list<array{label: string, color: ?string}> */
    private function globalOptions(string $field): array
    {
        return DB::table('task_field_options')->where('field', $field)->whereNull('board')->whereNull('archived_at')->orderBy('position')
            ->get(['label', 'color'])->map(fn (object $row): array => ['label' => $row->label, 'color' => $row->color])->all();
    }

    public function test_migration_unites_the_options_of_every_board_by_label_in_flow_order(): void
    {
        DB::table('task_field_options')->delete();
        $this->option('priority', 'tarefas', 'Crítica', '#df2f4a', 0);
        $this->option('priority', 'tarefas', 'Média', '#fdab3d', 1);
        $this->option('priority', 'backlog', 'Crítico', '#9d50dd', 0);
        $this->option('priority', 'backlog', 'Media', '#037f4c', 1);
        $this->option('priority', 'funil', 'Critico', '#333333', 0);
        $this->option('priority', 'funil', 'Média ', '#ffcb00', 1);
        $this->option('status', 'tarefas', 'Em progresso', '#fdab3d');
        $this->option('status', 'funil', 'Validado', '#037f4c');
        $this->option('status', 'funil', 'Adicionado no backlog', null, 1);
        $this->option('status', 'backlog', 'Adicionado ao Backlog');
        $media = Task::factory()->inBoard(TaskBoard::Backlog)->create(['priority' => 'Media']);
        $critico = Task::factory()->inBoard(TaskBoard::Funnel)->create(['priority' => 'Critico']);
        $user = User::factory()->create();
        $view = DB::table('task_saved_views')->insertGetId([
            'user_id' => $user->id, 'name' => 'Prioridades', 'board' => 'tarefas', 'filters' => '{}', 'mode' => 'list', 'created_at' => now(), 'updated_at' => now(),
            'config' => json_encode(['filter' => ['conjunction' => 'and', 'rules' => [
                ['column' => 'priority', 'operator' => 'is', 'value' => ['Media', 'Média']],
                ['conjunction' => 'or', 'rules' => [['column' => 'priority', 'operator' => 'is', 'value' => ['Critico']]]],
            ]]]),
        ]);
        $draft = DB::table('task_view_drafts')->insertGetId([
            'user_id' => $user->id, 'task_saved_view_id' => $view, 'mode' => 'list', 'created_at' => now(), 'updated_at' => now(),
            'config' => json_encode(['filter' => ['conjunction' => 'and', 'rules' => [['column' => 'priority', 'operator' => 'is', 'value' => ['Media']]]]]),
        ]);
        $automation = DB::table('board_automations')->insertGetId([
            'board' => 'backlog', 'name' => 'Prioridade média', 'enabled' => true, 'position' => 1, 'created_at' => now(), 'updated_at' => now(),
            'trigger' => json_encode(['type' => 'field_changed', 'field' => 'priority', 'from' => null, 'to' => 'Critico', 'on_create' => false]),
            'conditions' => json_encode([['field' => 'priority', 'operator' => 'is', 'value' => 'Media']]),
            'actions' => json_encode([['type' => 'set_field', 'field' => 'priority', 'value' => 'Media']]),
        ]);
        $events = DB::table('task_events')->count();

        $this->migrate();
        $this->migrate();

        $this->assertSame([
            ['label' => 'Crítico', 'color' => '#333333'], ['label' => 'Média', 'color' => '#ffcb00'], ['label' => 'Crítica', 'color' => '#df2f4a'],
        ], $this->globalOptions('priority'), 'Funil, Backlog e Tarefas, unidas pelo rótulo sem acento; fica o rótulo com acento e a cor da primeira.');
        $this->assertSame(['Validado', 'Adicionado no backlog', 'Adicionado ao Backlog', 'Em progresso'], array_column($this->globalOptions('status'), 'label'), 'Rótulos com palavras diferentes não se juntam.');
        $this->assertSame(0, DB::table('task_field_options')->whereNotNull('board')->whereNull('archived_at')->count());
        $this->assertSame(['Média', 'Crítico'], [$media->fresh()->priority, $critico->fresh()->priority]);
        $this->assertSame($events, DB::table('task_events')->count(), 'Corrigir a grafia não entra no histórico.');
        $rules = json_decode(DB::table('task_saved_views')->find($view)->config, true)['filter']['rules'];
        $this->assertSame([['Média'], ['Crítico']], [$rules[0]['value'], $rules[1]['rules'][0]['value']]);
        $this->assertSame(['Média'], json_decode(DB::table('task_view_drafts')->find($draft)->config, true)['filter']['rules'][0]['value']);
        $saved = DB::table('board_automations')->find($automation);
        $this->assertSame(['Crítico', 'Média', 'Média'], [json_decode($saved->trigger, true)['to'], json_decode($saved->conditions, true)[0]['value'], json_decode($saved->actions, true)[0]['value']]);
    }

    public function test_a_status_from_any_board_is_valid_for_a_task_of_any_board(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => 'Validado']);
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => 'Em progresso']);
        $task = Task::factory()->create(['board' => TaskBoard::Tasks, 'status' => 'Em progresso']);
        $other = Task::factory()->create(['board' => TaskBoard::Tasks, 'status' => 'Em progresso']);
        $user = User::factory()->withScreens(Screen::RawData)->canUpdateItems()->withTaskPermissions(['view', 'edit'])->create();
        $this->actingAs($user);

        $this->patchJson("/api/tasks/{$task->id}", ['status' => 'Validado'])->assertOk()->assertJsonPath('task.status', 'Validado');
        $this->postJson('/api/tasks/bulk-update', ['ids' => [$other->id], 'field' => 'status', 'value' => 'Validado'])->assertOk()->assertJsonPath('summary.updated', 1);
        $this->assertSame('Validado', $other->fresh()->status);
        $catalog = $this->getJson('/api/task-field-options?include_boards=1')->assertOk();
        $this->assertSame($catalog->json('boardOptions.tarefas.fields.status'), $catalog->json('boardOptions.funil.fields.status'));
        $this->assertSame(['Validado', 'Em progresso'], array_column($catalog->json('fields.status'), 'label'));
    }
}
