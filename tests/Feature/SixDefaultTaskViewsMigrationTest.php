<?php

namespace Tests\Feature;

use App\Models\TaskSavedView;
use App\Models\User;
use App\Support\TaskStatuses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Migration 2026_12_17_110000: só as seis visões padrão (Visão 360°, Triagem, Roadmap, Backlog, Sprint atual e
 * Suporte), com o filtro de status do escopo, sem mexer nas colunas da Sprint atual nem nas visões pessoais, e com volta.
 */
class SixDefaultTaskViewsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const ORDER = ['Visão 360°', 'Triagem', 'Roadmap', 'Backlog', 'Sprint atual', 'Suporte'];

    private function migration(): object
    {
        return require database_path('migrations/2026_12_17_110000_set_six_default_task_views.php');
    }

    /**
     * Volta ao estado de antes da migration (as visões padrão dos seeds antigos) para cada teste montar o seu.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->migration()->down();
    }

    /** @return array<string, array<string, mixed>> */
    private function sharedConfigs(): array
    {
        return TaskSavedView::query()->where('shared', true)->orderBy('position')->get()
            ->mapWithKeys(fn (TaskSavedView $view): array => [$view->name => $view->config ?? []])->all();
    }

    public function test_only_the_six_default_views_remain_with_the_scope_filters_keeping_the_sprint_columns_and_personal_views(): void
    {
        $this->assertContains('Épicos', array_keys($this->sharedConfigs()), 'O estado de antes tem as visões extras.');
        $sprint = TaskSavedView::query()->where('shared', true)->where('name', 'Sprint atual')->firstOrFail();
        $columns = ['columnOrder' => ['id', 'name', 'status'], 'hiddenColumns' => ['assignees'], 'columnWidths' => ['name' => 320]];
        $sprint->update(['config' => [...$sprint->config, ...$columns]]);
        $personalConfig = ['filter' => ['conjunction' => 'and', 'rules' => [['column' => 'status', 'operator' => 'is', 'value' => ['Pronto para começar']]]], 'archived' => true];
        $personal = TaskSavedView::factory()->for(User::factory())->create(['name' => 'Minha', 'config' => $personalConfig]);

        $this->migration()->up();
        $this->migration()->up();

        $configs = $this->sharedConfigs();
        $this->assertSame(self::ORDER, array_keys($configs));
        $rules = fn (string $name): array => $configs[$name]['filter']['rules'];
        $current = ['column' => 'sprints', 'operator' => 'is', 'value' => ['current']];
        $this->assertSame([], $rules('Visão 360°'));
        $this->assertSame([['column' => 'status', 'operator' => 'is', 'value' => ['Novo', 'Em análise']]], $rules('Triagem'));
        $this->assertSame([['column' => 'status', 'operator' => 'is', 'value' => ['Roadmap', 'Priorizado']]], $rules('Roadmap'));
        $this->assertSame([['column' => 'status', 'operator' => 'is', 'value' => ['Backlog']]], $rules('Backlog'));
        $this->assertSame([$current, ['column' => 'status', 'operator' => 'is', 'value' => TaskStatuses::SPRINT], ['column' => 'type', 'operator' => 'is_not', 'value' => ['Suporte']]], $rules('Sprint atual'));
        $this->assertSame([['column' => 'type', 'operator' => 'is', 'value' => ['Suporte']], $current, ['column' => 'status', 'operator' => 'is', 'value' => TaskStatuses::SPRINT]], $rules('Suporte'));
        $this->assertSame(['active'], array_values(array_unique(array_column($configs, 'archived'))));
        $this->assertSame($sprint->id, TaskSavedView::query()->where('shared', true)->where('name', 'Sprint atual')->value('id'));
        $this->assertSame($columns, array_intersect_key($configs['Sprint atual'], $columns), 'Colunas da Sprint atual não mudam.');
        $this->assertSame('status', $configs['Sprint atual']['groupBy']);
        $this->assertSame($personalConfig, $personal->fresh()->config, 'Visão pessoal não muda.');
    }

    public function test_down_restores_the_default_views_as_they_were(): void
    {
        $before = TaskSavedView::query()->where('shared', true)->orderBy('id')->get(['id', 'name', 'position', 'config'])->toArray();

        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame($before, TaskSavedView::query()->where('shared', true)->orderBy('id')->get(['id', 'name', 'position', 'config'])->toArray());
        $this->assertFalse(Schema::hasTable('task_saved_view_backups'));
    }

    public function test_rollback_restores_drafts_and_preferences_lost_when_extra_views_are_deleted(): void
    {
        $user = User::factory()->create();
        $extra = TaskSavedView::factory()->create(['user_id' => null, 'shared' => true, 'name' => 'Extra para rollback']);
        $timestamp = '2026-12-01 10:00:00';
        $preference = ['user_id' => $user->id, 'default_view_id' => $extra->id, 'last_view_id' => $extra->id, 'created_at' => $timestamp, 'updated_at' => $timestamp];
        $draft = ['user_id' => $user->id, 'task_saved_view_id' => $extra->id, 'mode' => 'board', 'config' => json_encode(['columnWidths' => ['name' => 411]]), 'created_at' => $timestamp, 'updated_at' => $timestamp];
        DB::table('task_view_preferences')->insert($preference);
        DB::table('task_view_drafts')->insert($draft);

        $this->migration()->up();
        $this->migration()->up();

        $this->assertDatabaseMissing('task_view_drafts', ['user_id' => $user->id]);
        $this->assertDatabaseHas('task_view_preferences', ['user_id' => $user->id, 'default_view_id' => null, 'last_view_id' => null]);

        $this->migration()->down();

        $this->assertDatabaseHas('task_view_preferences', $preference);
        $this->assertDatabaseHas('task_view_drafts', $draft);
        $this->assertFalse(Schema::hasTable('task_saved_view_user_backups'));

        $this->migration()->up();
        $this->migration()->down();
        $this->assertDatabaseHas('task_view_drafts', $draft);
    }

    public function test_rollback_keeps_later_preferences_and_drafts_and_does_not_recreate_deleted_users(): void
    {
        $user = User::factory()->create();
        $removedUser = User::factory()->create();
        $extra = TaskSavedView::factory()->create(['user_id' => null, 'shared' => true, 'name' => 'Extra para rollback']);
        $kept = TaskSavedView::query()->where('shared', true)->where('name', 'Roadmap')->firstOrFail();
        $timestamp = '2026-12-01 10:00:00';
        foreach ([$user, $removedUser] as $owner) {
            DB::table('task_view_preferences')->insert(['user_id' => $owner->id, 'default_view_id' => $extra->id, 'last_view_id' => $extra->id, 'created_at' => $timestamp, 'updated_at' => $timestamp]);
            DB::table('task_view_drafts')->insert(['user_id' => $owner->id, 'task_saved_view_id' => $kept->id, 'mode' => 'list', 'config' => '{}', 'created_at' => $timestamp, 'updated_at' => $timestamp]);
        }

        $this->migration()->up();
        DB::table('task_view_preferences')->where('user_id', $user->id)->update(['default_view_id' => $kept->id, 'last_view_id' => null, 'updated_at' => '2026-12-20 10:00:00']);
        DB::table('task_view_drafts')->where('user_id', $user->id)->update(['mode' => 'board', 'config' => '{"groupBy":"priority"}']);
        $removedUser->delete();

        $this->migration()->down();

        $this->assertDatabaseHas('task_view_preferences', ['user_id' => $user->id, 'default_view_id' => $kept->id, 'last_view_id' => null]);
        $this->assertDatabaseHas('task_view_drafts', ['user_id' => $user->id, 'mode' => 'board', 'config' => '{"groupBy":"priority"}']);
        $this->assertDatabaseMissing('task_view_preferences', ['user_id' => $removedUser->id]);
        $this->assertDatabaseMissing('task_view_drafts', ['user_id' => $removedUser->id]);
    }

    public function test_default_view_with_an_owner_is_reused_and_a_view_named_sprint_becomes_sprint_atual(): void
    {
        $owner = User::factory()->create();
        DB::table('task_saved_views')->where('shared', true)->where('name', 'Roadmap')->update(['user_id' => $owner->id]);
        DB::table('task_saved_views')->where('shared', true)->where('name', 'Sprint atual')->update(['name' => 'Sprint']);
        $roadmap = DB::table('task_saved_views')->where('shared', true)->where('name', 'Roadmap')->value('id');
        $sprint = DB::table('task_saved_views')->where('shared', true)->where('name', 'Sprint')->value('id');

        $this->migration()->up();

        $this->assertSame(self::ORDER, array_keys($this->sharedConfigs()));
        $this->assertSame($roadmap, DB::table('task_saved_views')->where('shared', true)->where('name', 'Roadmap')->value('id'));
        $this->assertSame($sprint, DB::table('task_saved_views')->where('shared', true)->where('name', 'Sprint atual')->value('id'));
    }
}
