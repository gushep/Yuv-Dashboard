<?php

namespace Tests\Feature;

use App\Models\FinalSync;
use App\Models\MondayConnection;
use App\Models\User;
use App\Screen;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A sincronização final com o Monday está bloqueada de forma definitiva desde a simplificação para os 12 status: nem o
 * botão das Configurações nem o comando leem o Monday, e o agendador não a roda mais.
 */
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
        Http::fake();
    }

    public function test_button_is_refused_with_the_reason_and_requires_the_settings_screen(): void
    {
        $this->actingAs(User::factory()->withScreens(Screen::Dashboard)->create())->postJson('/api/final-sync')->assertForbidden();
        $this->getJson('/api/final-sync')->assertForbidden();

        $admin = User::factory()->withScreens(Screen::Settings)->create();
        $this->actingAs($admin)->postJson('/api/final-sync', ['again' => true])->assertStatus(423)
            ->assertJsonPath('message', FinalSync::BLOCKED_MESSAGE)
            ->assertJsonPath('blocked', true);
        $this->getJson('/api/final-sync')->assertOk()
            ->assertJsonPath('blocked', true)
            ->assertJsonPath('blockedReason', FinalSync::BLOCKED_MESSAGE)
            ->assertJsonPath('inProgress', false);

        $this->assertSame(0, FinalSync::query()->count());
        Http::assertNothingSent();
    }

    public function test_command_refuses_and_marks_requests_left_pending_as_failed_without_reading_monday(): void
    {
        $pending = FinalSync::query()->create(['status' => FinalSync::PENDING]);

        $this->artisan('metrics:final-sync', ['--pending' => true])->expectsOutputToContain('bloqueada de forma definitiva')->assertFailed();
        $this->artisan('metrics:final-sync')->assertFailed();

        $pending->refresh();
        $this->assertSame([FinalSync::FAILED, FinalSync::BLOCKED_MESSAGE], [$pending->status, $pending->error]);
        $this->assertSame(1, FinalSync::query()->count());
        Http::assertNothingSent();
    }

    public function test_scheduler_no_longer_runs_the_final_sync_nor_pulls_from_monday_with_the_metrics_source(): void
    {
        config(['metrics.pull_from_monday' => true]);
        $events = collect(app(Schedule::class)->events())->keyBy(fn (Event $event): string => trim(str($event->command)->after('artisan')->replace(["'", '"'], '')));
        $due = fn (string $command): bool => $events[$command]->filtersPass($this->app);

        $this->assertFalse($events->keys()->contains(fn (string $command): bool => str_starts_with($command, 'metrics:final-sync')));
        $this->assertFalse($due('monday:refresh'));
        $this->assertFalse($due('metrics:pull-monday'));
    }
}
