<?php

namespace Tests\Feature;

use App\Models\DailyAction;
use App\Models\MondayActivityEvent;
use App\Models\MondayConnection;
use App\Models\Task;
use App\Models\User;
use App\Notifications\DailyDigestNotification;
use App\Screen;
use App\Services\MondaySnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Tests\TestCase;

class DailyDigestTest extends TestCase
{
    use RefreshDatabase;

    public function test_digest_lists_status_changes_with_previous_and_new_status_and_the_person_actions(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 08:05', 'America/Sao_Paulo'));
        $ana = $this->subscriber('10');
        $this->statusChange('901', 'Backlog', 'Em progresso', '2026-12-01 10:00');
        $this->statusChange('901', 'Em progresso', 'QA - Testes', '2026-12-01 15:00');
        $this->statusChange('901', 'QA - Testes', 'Implementado', '2026-12-02 07:00');
        DailyAction::factory()->create(['responsible_id' => $ana->id, 'description' => 'Liberar acesso ao QA', 'opened_at' => Carbon::parse('2026-12-01 09:30', 'America/Sao_Paulo')]);
        $this->fakeMonday();
        Notification::fake();

        $this->artisan('notifications:digest')->assertSuccessful();

        Notification::assertSentTo($ana, DailyDigestNotification::class, fn (DailyDigestNotification $mail): bool => $mail->digest['period'] === 'ontem (01/12)'
            && count($mail->digest['status']) === 1
            && $mail->digest['status'][0]['from'] === 'Backlog' && $mail->digest['status'][0]['to'] === 'QA - Testes' && $mail->digest['status'][0]['count'] === 2
            && $mail->digest['actions'][0]['label'] === 'Nova' && $mail->digest['actions'][0]['description'] === 'Liberar acesso ao QA');
        $this->assertNotNull($ana->fresh()->notificationPreferences()->lastDigestAt);
    }

    public function test_digest_waits_for_the_chosen_hour_and_goes_only_once_a_day(): void
    {
        $this->travelTo(Carbon::parse('2026-12-02 07:30', 'America/Sao_Paulo'));
        $ana = $this->subscriber('10');
        $this->statusChange('901', 'Backlog', 'Em progresso', '2026-12-01 10:00');
        $this->fakeMonday();
        Notification::fake();

        $this->artisan('notifications:digest')->assertSuccessful();
        Notification::assertNothingSent();

        $this->travelTo(Carbon::parse('2026-12-02 09:00', 'America/Sao_Paulo'));
        $this->artisan('notifications:digest')->assertSuccessful();
        $this->travelTo(Carbon::parse('2026-12-02 10:00', 'America/Sao_Paulo'));
        $this->artisan('notifications:digest')->assertSuccessful();

        Notification::assertSentToTimes($ana, DailyDigestNotification::class, 1);
    }

    public function test_monday_digest_covers_friday_to_sunday_and_days_without_changes_send_nothing(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 08:05', 'America/Sao_Paulo'));
        $ana = $this->subscriber('10');
        $quiet = $this->subscriber('40');
        $this->statusChange('901', 'Backlog', 'Em progresso', '2026-12-04 16:00');
        $this->fakeMonday();
        Notification::fake();

        $this->artisan('notifications:digest')->assertSuccessful();

        Notification::assertSentTo($ana, DailyDigestNotification::class, fn (DailyDigestNotification $mail): bool => $mail->digest['period'] === 'de 04/12 a 06/12');
        Notification::assertNotSentTo($quiet, DailyDigestNotification::class);
    }

    public function test_digest_includes_own_task_changes_without_monday_and_skips_the_person_own_changes_and_mirrored_cards(): void
    {
        config(['metrics.mirror_to_monday' => true]);
        $this->travelTo(Carbon::parse('2026-12-02 08:05', 'America/Sao_Paulo'));
        $ana = $this->subscriber('10');
        $bruno = User::factory()->create(['name' => 'Bruno']);
        $own = Task::factory()->create(['name' => 'Filtro salvo', 'status' => 'Backlog']);
        $own->assignees()->sync([$ana->id]);
        $mirrored = Task::factory()->create(['name' => 'Card espelhado', 'monday_item_id' => '901']);
        $mirrored->assignees()->sync([$ana->id]);
        $yesterday = fn (string $time): Carbon => Carbon::parse("2026-12-01 {$time}", 'America/Sao_Paulo');
        $own->recordEvent('status', 'Backlog', 'Em progresso', $bruno, at: $yesterday('10:00'));
        $own->recordEvent('status', 'Em progresso', 'QA - Testes', $bruno, at: $yesterday('15:00'));
        $own->recordEvent('priority', 'Média', 'Alta', $ana, at: $yesterday('16:00'));
        $own->recordEvent('priority', 'Alta', 'Baixa', $bruno, source: 'import', at: $yesterday('17:00'));
        $mirrored->recordEvent('status', 'Backlog', 'Em progresso', $bruno, at: $yesterday('11:00'));
        Notification::fake();

        $this->artisan('notifications:digest')->assertSuccessful();

        Notification::assertSentTo($ana, DailyDigestNotification::class, fn (DailyDigestNotification $mail): bool => count($mail->digest['status']) === 1
            && $mail->digest['status'][0]['item_name'] === 'Filtro salvo' && $mail->digest['status'][0]['from'] === 'Backlog'
            && $mail->digest['status'][0]['to'] === 'QA - Testes' && $mail->digest['status'][0]['count'] === 2 && $mail->digest['status'][0]['actor'] === 'Bruno'
            && $mail->digest['status'][0]['item_url'] === url('/tarefas').'?task='.$own->id
            && $mail->digest['changes'] === []);
    }

    public function test_digest_with_own_tasks_source_reads_only_the_metrics_history_without_calling_monday(): void
    {
        config(['metrics.tasks_source' => 'metrics', 'metrics.mirror_to_monday' => true]);
        $this->travelTo(Carbon::parse('2026-12-02 08:05', 'America/Sao_Paulo'));
        $ana = $this->subscriber('10');
        $bruno = User::factory()->create(['name' => 'Bruno']);
        $this->statusChange('901', 'Backlog', 'Em progresso', '2026-12-01 10:00');
        $task = Task::factory()->create(['name' => 'Card espelhado', 'status' => 'Backlog', 'monday_item_id' => '901']);
        $task->assignees()->sync([$ana->id]);
        $task->recordEvent('status', 'Backlog', 'QA - Testes', $bruno, at: Carbon::parse('2026-12-01 15:00', 'America/Sao_Paulo'));
        $this->fakeMonday();
        Notification::fake();

        $this->artisan('notifications:digest')->assertSuccessful();

        Http::assertNothingSent();
        Notification::assertSentTo($ana, DailyDigestNotification::class, fn (DailyDigestNotification $mail): bool => count($mail->digest['status']) === 1
            && $mail->digest['status'][0]['item_name'] === 'Card espelhado' && $mail->digest['status'][0]['to'] === 'QA - Testes');
    }

    private function subscriber(string $mondayId): User
    {
        return User::factory()->notifying(['channel' => 'email', 'email_frequency' => 'daily', 'digest_hour' => 8, 'enabled_at' => '2026-11-01T00:00:00-03:00'])
            ->withScreens(Screen::RawData, Screen::DailyScrum)->create(['monday_user_id' => $mondayId]);
    }

    private function statusChange(string $item, string $from, string $to, string $at): void
    {
        MondayActivityEvent::factory()->create([
            'board_id' => '123', 'item_id' => $item, 'column_id' => 'status', 'user_id' => '20', 'occurred_at' => Carbon::parse($at, 'America/Sao_Paulo')->utc(),
            'previous_value' => ['label' => ['text' => $from]], 'value' => ['label' => ['text' => $to]],
        ]);
    }

    private function fakeMonday(): void
    {
        $connection = MondayConnection::current();
        $connection->board_id = '123';
        $connection->token = 'token-secreto';
        $connection->column_map = ['Status' => 'status'];
        $connection->save();
        $this->mock(MondaySnapshotService::class, fn (MockInterface $mock) => $mock->shouldReceive('current')->andReturn(['rows' => [
            ['Id' => '901', 'Nome' => 'Persistência de Filtros', 'Url' => 'https://monday.com/boards/123/pulses/901'],
        ], 'unassignedSupport' => []]));
        Http::preventStrayRequests();
        Http::fake(['api.monday.com/v2' => fn (Request $request) => str_contains((string) $request['query'], 'subscribers')
            ? Http::response(['data' => ['items' => [['id' => '901', 'creator_id' => null, 'subscribers' => [['id' => '10']]]]]])
            : Http::response(['data' => ['users' => [['id' => '20', 'name' => 'Bruno']]]])]);
    }
}
