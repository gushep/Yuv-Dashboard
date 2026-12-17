<?php

namespace Tests\Feature;

use App\Console\Commands\RunFinalSync;
use App\Models\FinalSync;
use App\Models\MondayConnection;
use App\Models\User;
use App\Screen;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FinalSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['metrics.tasks_source' => 'metrics', 'metrics.mirror_to_monday' => false]);
        MondayConnection::current()->forceFill([
            'board_id' => '100', 'roadmap_board_id' => '200', 'backlog_board_id' => '300', 'token' => 'token-secreto',
            'column_map' => ['Status' => 'status', 'Sprint' => 'sprint'],
        ])->save();
        Http::preventStrayRequests();
        Http::fake(['api.monday.com/v2' => fn (Request $request) => $this->emptyMonday($request)]);
    }

    public function test_button_records_a_pending_request_without_calling_monday_and_requires_the_settings_screen(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Dashboard)->create())->postJson('/api/final-sync')->assertForbidden();
        $this->getJson('/api/final-sync')->assertForbidden();

        $admin = User::factory()->withScreens(Screen::Settings)->create(['name' => 'Ana Admin']);
        $this->actingAs($admin)->postJson('/api/final-sync')->assertCreated()
            ->assertJsonPath('latest.status', FinalSync::PENDING)
            ->assertJsonPath('latest.requestedBy', 'Ana Admin')
            ->assertJsonPath('inProgress', true);
        $this->postJson('/api/final-sync')->assertConflict();

        $this->assertSame(1, FinalSync::query()->count());
        Http::assertNothingSent();
    }

    public function test_scheduler_runs_the_pending_request_in_sequence_and_records_the_result(): void
    {
        $admin = User::factory()->withScreens(Screen::Settings)->create();
        $this->actingAs($admin)->postJson('/api/final-sync')->assertCreated();

        $this->artisan('metrics:final-sync', ['--pending' => true])->assertSuccessful();

        $sync = FinalSync::query()->sole();
        $this->assertSame(FinalSync::SUCCEEDED, $sync->status);
        $this->assertSame($admin->id, $sync->requested_by);
        $this->assertNotNull($sync->started_at);
        $this->assertNotNull($sync->finished_at);
        $this->assertNull($sync->error);
        foreach (FinalSync::STEPS as $step) {
            $this->assertStringContainsString($step['label'], (string) $sync->output);
        }
        Http::assertSent(fn (Request $request): bool => str_contains((string) $request['query'], 'items_page'));
        Http::assertNotSent(fn (Request $request): bool => str_contains((string) $request['query'], 'mutation'));

        $this->getJson('/api/final-sync')->assertOk()
            ->assertJsonPath('latest.status', FinalSync::SUCCEEDED)
            ->assertJsonPath('lastSucceededAt', $sync->finished_at->toIso8601String())
            ->assertJsonPath('inProgress', false);
        $this->postJson('/api/final-sync')->assertUnprocessable();
        $this->postJson('/api/final-sync', ['again' => true])->assertCreated()->assertJsonPath('latest.status', FinalSync::PENDING);
    }

    public function test_scheduler_does_nothing_without_a_pending_request(): void
    {
        $this->artisan('metrics:final-sync', ['--pending' => true])->assertSuccessful();

        $this->assertSame(0, FinalSync::query()->count());
        Http::assertNothingSent();
    }

    public function test_lock_prevents_two_runs_at_the_same_time(): void
    {
        FinalSync::query()->create(['status' => FinalSync::PENDING]);
        $lock = Cache::lock(RunFinalSync::LOCK, 60);
        $lock->get();

        $this->artisan('metrics:final-sync', ['--pending' => true])->expectsOutputToContain('já está em execução')->assertSuccessful();

        $this->assertSame(FinalSync::PENDING, FinalSync::query()->sole()->status);
        Http::assertNothingSent();
        $lock->release();
    }

    public function test_failed_step_is_recorded_and_stops_the_sequence(): void
    {
        MondayConnection::current()->forceFill(['board_id' => ''])->save();

        $this->artisan('metrics:final-sync')->assertFailed();

        $sync = FinalSync::query()->sole();
        $this->assertSame(FinalSync::FAILED, $sync->status);
        $this->assertNull($sync->requested_by);
        $this->assertStringContainsString(FinalSync::STEPS['import']['label'], (string) $sync->error);
        $this->assertStringNotContainsString(FinalSync::STEPS['field-options']['label'], (string) $sync->output);
        Http::assertNothingSent();
    }

    public function test_scheduler_pulls_from_monday_only_with_the_monday_source_and_checks_final_sync_requests(): void
    {
        config(['metrics.pull_from_monday' => true]);
        $events = collect(app(Schedule::class)->events())->keyBy(fn (Event $event): string => trim(str($event->command)->after('artisan')->replace(["'", '"'], '')));
        $due = fn (string $command): bool => $events[$command]->filtersPass($this->app);

        $this->assertFalse($due('monday:refresh'));
        $this->assertFalse($due('metrics:pull-monday'));
        $this->assertTrue($due('metrics:final-sync --pending'));
        $this->assertSame('* * * * *', $events['metrics:final-sync --pending']->expression);

        config(['metrics.tasks_source' => 'monday']);
        $this->assertTrue($due('monday:refresh'));
        $this->assertTrue($due('metrics:pull-monday'));
    }

    /** Monday sem itens: cada consulta da importação e das opções volta vazia. */
    private function emptyMonday(Request $request): mixed
    {
        $query = (string) $request['query'];
        $column = fn (string $id, string $title, string $type, array $settings): array => ['id' => $id, 'title' => $title, 'type' => $type, 'settings_str' => json_encode($settings)];
        $columns = match ((string) ($request['variables']['board'][0] ?? '')) {
            '100' => [$column('status', 'Status', 'status', ['labels' => ['0' => 'Backlog']]), $column('sprint', 'Sprint', 'board_relation', ['boardIds' => [400]]), $column('epic', 'Épico', 'board_relation', ['boardIds' => [500]])],
            '400' => [$column('sprint_timeline', 'Cronograma do sprint', 'timeline', [])],
            default => [$column('status', 'Status', 'status', ['labels' => ['0' => 'Backlog']])],
        };

        return Http::response(['data' => match (true) {
            str_contains($query, 'activity_logs') => ['boards' => [['activity_logs' => []]]],
            str_contains($query, 'users(') => ['users' => []],
            str_contains($query, '{ columns') => ['boards' => [['columns' => $columns]]],
            str_contains($query, 'items_page') => ['boards' => [['items_page' => ['cursor' => null, 'items' => []]]]],
            default => ['items' => [], 'boards' => []],
        }]);
    }
}
