<?php

namespace Tests\Feature;

use App\Models\MondayConnection;
use App\Models\TaskFieldOption;
use App\Support\TaskStatuses;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TaskFieldOptionSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        MondayConnection::current()->update(['token' => 'token-teste']);
        Http::preventStrayRequests();
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{id: string, title: string, type: string, settings_str: string}
     */
    private function column(string $id, string $title, array $settings, string $type = 'status'): array
    {
        return ['id' => $id, 'title' => $title, 'type' => $type, 'settings_str' => json_encode($settings)];
    }

    private function fakeMonday(): void
    {
        $funnel = [
            $this->column('status', 'Status', [
                'labels' => ['0' => 'Em análise', '1' => 'Novo', '2' => 'Antigo'],
                'labels_colors' => ['0' => ['color' => '#fdab3d'], '1' => ['color' => '#c4c4c4'], '2' => ['color' => '#000000']],
                'labels_positions_v2' => ['0' => 1, '1' => 0, '2' => 2],
                'deactivated_labels' => [2],
            ]),
            $this->column('tipo', 'Tipo', ['labels' => [['id' => 1, 'name' => 'Bug', 'color' => '#e2445c'], ['id' => 2, 'name' => 'Melhoria', 'color' => '#00c875']]]),
            $this->column('severidade', 'Severidade', ['labels' => ['0' => 'Alta']]),
        ];
        $backlog = [$this->column('status', 'Status', ['labels' => ['0' => 'Refinar']])];
        $tasks = [
            $this->column('status_old', 'Status', ['labels' => ['0' => 'Não usar']]),
            $this->column('status_mapped', 'Situação', ['labels' => ['0' => 'Backlog', '1' => 'Em progresso']]),
            $this->column('prioridade', 'Prioridade', ['labels' => ['0' => 'Crítica']]),
            $this->column('planejada', 'Planejada', ['labels' => ['0' => 'Planejada', '1' => 'Não Planejado'], 'labels_colors' => ['0' => ['color' => '#00c875'], '1' => ['color' => '#e2445c']]]),
        ];
        $byBoard = ['18401224089' => $funnel, '18432927592' => $backlog, '18413632359' => $tasks];
        Http::fake(['api.monday.com/v2' => fn (Request $request) => Http::response(['data' => ['boards' => [['columns' => $byBoard[$request['variables']['board'][0]]]]]])]);
    }

    public function test_sync_adds_the_active_labels_of_every_board_with_color_to_the_global_catalog(): void
    {
        MondayConnection::current()->update(['board_id' => '18413632359', 'column_map' => ['Status' => 'status_mapped']]);
        $this->fakeMonday();

        $this->artisan('monday:sync-field-options')->assertSuccessful();

        $this->assertSame(['Novo', 'Em análise', 'Backlog'], array_column(TaskFieldOption::labels('status', TaskBoard::Funnel), 'label'));
        $this->assertSame(TaskFieldOption::labels('status', TaskBoard::Funnel), TaskFieldOption::labels('status', TaskBoard::Tasks));
        $this->assertSame([['label' => 'Bug', 'color' => '#e2445c'], ['label' => 'Melhoria', 'color' => '#00c875']], TaskFieldOption::labels('type'));
        $this->assertSame(['Alta', 'Crítica'], array_column(TaskFieldOption::labels('priority'), 'label'));
        $this->assertSame(['Planejada', 'Não Planejado'], array_column(TaskFieldOption::labels('planned'), 'label'));
        $this->assertSame('#c4c4c4', TaskFieldOption::query()->whereNull('board')->where('label', 'Novo')->value('color'));
        $this->assertSame(0, TaskFieldOption::query()->whereNotNull('board')->whereNull('archived_at')->count());
        Http::assertNotSent(fn (Request $request): bool => str_starts_with(trim((string) $request['query']), 'mutation'));
    }

    public function test_running_the_sync_again_does_not_duplicate_nor_touch_options_managed_in_metrics(): void
    {
        $this->fakeMonday();
        $this->artisan('monday:sync-field-options')->assertSuccessful();
        TaskFieldOption::query()->whereNull('board')->where('label', 'Em análise')->update(['archived_at' => now()]);
        TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => 'Só no Metrics', 'position' => 99]);
        $total = TaskFieldOption::query()->count();

        $this->artisan('monday:sync-field-options')->assertSuccessful();

        $this->assertSame($total, TaskFieldOption::query()->count());
        $this->assertSame(['Novo', 'Só no Metrics'], array_column(TaskFieldOption::labels('status'), 'label'));
    }

    public function test_old_statuses_archived_by_the_simplification_are_neither_recreated_nor_reactivated(): void
    {
        MondayConnection::current()->update(['board_id' => '18413632359', 'column_map' => ['Status' => 'status_mapped']]);
        $archived = TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => 'Em progresso', 'archived_at' => now()]);
        $this->fakeMonday();

        $this->artisan('monday:sync-field-options')->assertSuccessful();

        $this->assertNotNull($archived->fresh()->archived_at);
        $this->assertSame(1, TaskFieldOption::query()->where('field', 'status')->where('label', 'Em progresso')->count());
        $this->assertFalse(TaskFieldOption::query()->where('field', 'status')->whereIn('label', ['Refinar', 'Antigo', 'Não usar'])->exists());
        $this->assertSame([], array_diff(TaskFieldOption::query()->where('field', 'status')->whereNull('archived_at')->pluck('label')->all(), TaskStatuses::OFFICIAL));
        $this->assertTrue(TaskFieldOption::query()->where(['field' => 'type', 'label' => 'Melhoria'])->exists());
    }

    public function test_a_board_deleted_on_monday_is_skipped_and_keeps_its_options(): void
    {
        $kept = TaskFieldOption::factory()->create(['field' => 'status', 'board' => null, 'label' => 'Falta Escopo']);
        Http::fake(['api.monday.com/v2' => function (Request $request) {
            if (str_contains((string) $request['query'], 'state: all')) {
                return Http::response(['data' => ['boards' => [['id' => '18432927592', 'state' => 'deleted']]]]);
            }
            $board = $request['variables']['board'][0];

            return Http::response(['data' => ['boards' => $board === '18432927592' ? [] : [['columns' => [$this->column('status', 'Status', ['labels' => ['0' => 'Novo']])]]]]]);
        }]);

        $this->artisan('monday:sync-field-options')
            ->expectsOutputToContain('backlog: quadro excluído no Monday')
            ->assertSuccessful();

        $this->assertModelExists($kept);
        $this->assertTrue(TaskFieldOption::query()->whereNull('board')->where(['field' => 'status', 'label' => 'Novo'])->exists());
    }

    public function test_without_a_monday_token_nothing_is_read(): void
    {
        MondayConnection::current()->update(['token' => null]);
        $total = TaskFieldOption::query()->count();

        $this->artisan('monday:sync-field-options')->expectsOutputToContain('Monday não configurado')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame($total, TaskFieldOption::query()->count());
    }
}
