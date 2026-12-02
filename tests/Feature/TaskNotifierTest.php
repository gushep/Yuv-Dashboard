<?php

namespace Tests\Feature;

use App\Models\DailyAction;
use App\Models\MondayActivityEvent;
use App\Models\MondayConnection;
use App\Models\MondayItemComment;
use App\Models\User;
use App\Notifications\TaskActivityNotification;
use App\Notifications\TaskChangesMail;
use App\Notifications\TaskCommentMail;
use App\Screen;
use App\Services\TaskNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TaskNotifierTest extends TestCase
{
    use RefreshDatabase;

    /** Inscritos do card 901 no Monday: a Ana (10) e o Bruno (20). */
    private const INVOLVED = ['901' => ['10', '20'], '902' => ['20']];

    public function test_involved_person_gets_the_status_change_in_the_bell_with_previous_and_new_status(): void
    {
        Notification::fake();
        $ana = $this->person('10');
        $outsider = $this->person('30');
        $this->statusChange('901', from: 'Backlog', to: 'Em progresso', by: '20');
        $this->fakeMonday();

        $sent = app(TaskNotifier::class)->run($this->connection(), $this->snapshot());

        $this->assertSame(['platform' => 1, 'emails' => 0], $sent);
        Notification::assertSentTo($ana, TaskActivityNotification::class, fn (TaskActivityNotification $notification): bool => $notification->change['from'] === 'Backlog'
            && $notification->change['to'] === 'Em progresso' && $notification->change['actor'] === 'Bruno' && $notification->change['item_name'] === 'Persistência de Filtros'
            && $notification->change['item_url'] === url('/tarefas').'?item=901');
        Notification::assertNotSentTo($outsider, TaskActivityNotification::class);
        $this->assertSame(0, MondayActivityEvent::query()->whereNull('user_notified_at')->count());
    }

    public function test_everyone_who_interacted_with_the_task_is_involved(): void
    {
        Notification::fake();
        $changedBefore = $this->person('40');
        $mentioned = $this->person('50');
        $dailyOnly = User::factory()->notifying()->withScreens(Screen::RawData)->create(['monday_user_id' => null]);
        DailyAction::factory()->create(['item_id' => '902', 'responsible_id' => $dailyOnly->id]);
        MondayActivityEvent::factory()->create(['board_id' => '123', 'item_id' => '902', 'column_id' => 'prioridade', 'user_id' => '40',
            'occurred_at' => now()->subDays(3), 'user_notified_at' => now()->subDays(3)]);
        $this->statusChange('902', from: 'Backlog', to: 'Em progresso', by: '20');
        $this->fakeMonday(updates: [[
            'id' => '777', 'item_id' => '902', 'creator_id' => '20', 'created_at' => now()->subMinutes(30)->toIso8601ZuluString(), 'text_body' => '@Eva pode olhar?',
            'body' => '<p><a class="user_mention_editor router" href="https://acme.monday.com/users/50" data-mention-type="User" data-mention-id="50">@Eva</a> pode olhar?</p>',
        ]]);

        app(TaskNotifier::class)->run($this->connection(), $this->snapshot());

        $this->assertSame(['50'], MondayItemComment::query()->first()->mentions);
        foreach ([$changedBefore, $mentioned, $dailyOnly] as $person) {
            Notification::assertSentTo($person, TaskActivityNotification::class, fn (TaskActivityNotification $notification): bool => $notification->change['kind'] === 'status');
        }
    }

    public function test_nobody_is_warned_about_what_they_did_themselves(): void
    {
        Notification::fake();
        $bruno = $this->person('20');
        $this->statusChange('901', from: 'Backlog', to: 'Em progresso', by: '20');
        $this->fakeMonday();

        app(TaskNotifier::class)->run($this->connection(), $this->snapshot());

        Notification::assertNothingSentTo($bruno);
    }

    public function test_each_change_email_groups_the_changes_of_a_task_in_one_email(): void
    {
        Notification::fake();
        $ana = $this->person('10', ['channel' => 'email', 'email_frequency' => 'each']);
        $this->statusChange('901', from: 'Backlog', to: 'Em progresso', by: '20');
        MondayActivityEvent::factory()->create(['board_id' => '123', 'item_id' => '901', 'column_id' => 'prioridade', 'user_id' => '20', 'occurred_at' => now()->subMinutes(3),
            'previous_value' => ['label' => ['text' => 'Média']], 'value' => ['label' => ['text' => 'Alta']]]);
        $this->fakeMonday();

        app(TaskNotifier::class)->run($this->connection(), $this->snapshot());

        Notification::assertSentToTimes($ana, TaskChangesMail::class, 1);
        Notification::assertSentTo($ana, TaskChangesMail::class, fn (TaskChangesMail $mail): bool => count($mail->changes) === 2 && $mail->changes[1]['field'] === 'Prioridade');
        Notification::assertNotSentTo($ana, TaskActivityNotification::class);
    }

    public function test_all_tasks_email_reaches_who_is_not_involved_but_the_bell_does_not(): void
    {
        Notification::fake();
        $gestor = $this->person('30', ['channel' => 'both', 'email_scope' => 'all', 'email_frequency' => 'each']);
        $this->statusChange('901', from: 'Backlog', to: 'Em progresso', by: '20');
        $this->fakeMonday();

        app(TaskNotifier::class)->run($this->connection(), $this->snapshot());

        Notification::assertSentTo($gestor, TaskChangesMail::class, fn (TaskChangesMail $mail): bool => $mail->involved === false);
        Notification::assertNotSentTo($gestor, TaskActivityNotification::class);
    }

    public function test_daily_digest_choice_sends_no_email_per_change(): void
    {
        Notification::fake();
        $ana = $this->person('10', ['channel' => 'email', 'email_frequency' => 'daily']);
        $this->statusChange('901', from: 'Backlog', to: 'Em progresso', by: '20');
        $this->fakeMonday();

        app(TaskNotifier::class)->run($this->connection(), $this->snapshot());

        Notification::assertNothingSentTo($ana);
    }

    public function test_new_comment_is_copied_and_warns_involved_people_except_the_author_written_through_the_metrics(): void
    {
        Notification::fake();
        $ana = $this->person('10', ['channel' => 'both', 'email_frequency' => 'daily']);
        $bruno = $this->person('20', ['channel' => 'both'], 'Bruno');
        $this->fakeMonday(updates: [[
            'id' => '555', 'item_id' => '901', 'creator_id' => '99', 'created_at' => now()->subMinutes(2)->toIso8601ZuluString(),
            'text_body' => "Subi a correção em QA.\n\nEnviado por Bruno pelo Yuv Sprint Metrics",
        ]]);

        app(TaskNotifier::class)->run($this->connection(), $this->snapshot());

        $this->assertDatabaseHas('monday_item_comments', ['monday_update_id' => '555', 'author_name' => 'Bruno', 'body' => 'Subi a correção em QA.', 'creator_id' => null]);
        Notification::assertSentTo($ana, TaskActivityNotification::class, fn (TaskActivityNotification $notification): bool => $notification->change['kind'] === 'comment');
        Notification::assertSentTo($ana, TaskCommentMail::class);
        Notification::assertNothingSentTo($bruno);
        $this->assertNotNull(MondayItemComment::query()->first()->notified_at);
    }

    public function test_new_responsible_gets_task_assigned_even_before_being_subscribed(): void
    {
        Notification::fake();
        $carla = $this->person('30');
        MondayActivityEvent::factory()->create(['board_id' => '123', 'item_id' => '902', 'column_id' => 'resp', 'user_id' => '20', 'occurred_at' => now()->subMinutes(3),
            'previous_value' => [], 'value' => ['personsAndTeams' => [['id' => 30, 'kind' => 'person']]]]);
        $this->fakeMonday();

        app(TaskNotifier::class)->run($this->connection(), $this->snapshot());

        Notification::assertSentTo($carla, TaskActivityNotification::class, fn (TaskActivityNotification $notification): bool => $notification->change['kind'] === 'assigned'
            && $notification->change['to'] === 'Carla');
    }

    public function test_changes_before_turning_notifications_on_or_too_old_are_only_marked(): void
    {
        Notification::fake();
        $this->person('10', ['enabled_at' => now()->toIso8601String()]);
        $this->statusChange('901', from: 'Backlog', to: 'Em progresso', by: '20', minutesAgo: 5);
        $old = $this->statusChange('901', from: 'Em progresso', to: 'Implementado', by: '20', minutesAgo: 200);
        $this->fakeMonday();

        app(TaskNotifier::class)->run($this->connection(), $this->snapshot());

        Notification::assertNothingSent();
        $this->assertNotNull($old->fresh()->user_notified_at);
    }

    public function test_monday_failure_keeps_the_changes_for_the_next_round(): void
    {
        Notification::fake();
        $this->person('10');
        $change = $this->statusChange('901', from: 'Backlog', to: 'Em progresso', by: '20');
        Http::preventStrayRequests();
        Http::fake(['api.monday.com/v2' => Http::response(['errors' => [['message' => 'fora do ar']]], 500)]);

        $sent = app(TaskNotifier::class)->run($this->connection(), $this->snapshot());

        $this->assertSame(['platform' => 0, 'emails' => 0], $sent);
        $this->assertNull($change->fresh()->user_notified_at);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function person(string $mondayId, array $settings = [], ?string $name = null): User
    {
        return User::factory()->notifying($settings)->withScreens(Screen::RawData)
            ->create(['monday_user_id' => $mondayId, ...($name ? ['name' => $name] : [])]);
    }

    private function statusChange(string $item, string $from, string $to, string $by, int $minutesAgo = 5): MondayActivityEvent
    {
        return MondayActivityEvent::factory()->create([
            'board_id' => '123', 'item_id' => $item, 'column_id' => 'status', 'user_id' => $by, 'occurred_at' => now()->subMinutes($minutesAgo),
            'previous_value' => ['label' => ['text' => $from]], 'value' => ['label' => ['text' => $to]],
        ]);
    }

    /**
     * Respostas do Monday: comentários do quadro, inscritos dos cards e nomes das pessoas.
     *
     * @param  list<array<string, mixed>>  $updates
     */
    private function fakeMonday(array $updates = []): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.monday.com/v2' => function (Request $request) use ($updates) {
            $query = (string) $request['query'];
            if (str_contains($query, 'updates(')) {
                return Http::response(['data' => ['boards' => [['updates' => $updates]]]]);
            }
            if (str_contains($query, 'subscribers')) {
                return Http::response(['data' => ['items' => array_map(fn (string $id): array => [
                    'id' => $id, 'creator_id' => null, 'subscribers' => array_map(fn (string $person): array => ['id' => $person], self::INVOLVED[$id] ?? []),
                ], array_map('strval', $request['variables']['ids']))]]);
            }

            return Http::response(['data' => ['users' => [['id' => '10', 'name' => 'Ana'], ['id' => '20', 'name' => 'Bruno'], ['id' => '30', 'name' => 'Carla']]]]);
        }]);
    }

    private function connection(): MondayConnection
    {
        $connection = MondayConnection::current();
        $connection->board_id = '123';
        $connection->token = 'token-secreto';
        $connection->column_map = ['Status' => 'status', 'Prioridade' => 'prioridade', 'Responsavel' => 'resp'];
        $connection->save();

        return $connection;
    }

    /**
     * @return array{rows: list<array<string, mixed>>, unassignedSupport: list<array<string, mixed>>}
     */
    private function snapshot(): array
    {
        return ['rows' => [
            ['Id' => '901', 'Nome' => 'Persistência de Filtros', 'Url' => 'https://monday.com/boards/123/pulses/901', 'Sprint' => 21, 'Tipo' => 'Melhoria', 'Prioridade' => 'Alta'],
            ['Id' => '902', 'Nome' => 'Grid de mídias', 'Url' => 'https://monday.com/boards/123/pulses/902', 'Sprint' => 21],
        ], 'unassignedSupport' => []];
    }
}
