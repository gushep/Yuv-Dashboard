<?php

namespace Tests\Feature;

use App\Models\DailyAction;
use App\Models\RetrospectiveAction;
use App\Models\User;
use App\Notifications\CeremonyActionNotification;
use App\Screen;
use App\Services\CeremonyActionNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class CeremonyActionNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_action_registered_for_someone_warns_the_responsible_in_the_bell(): void
    {
        $responsible = User::factory()->notifying()->withScreens(Screen::DailyScrum)->create();
        $opener = User::factory()->create(['name' => 'Rafael']);
        Notification::fake();

        $this->actingAs($opener);
        DailyAction::factory()->create(['responsible_id' => $responsible->id, 'opened_by' => $opener->id, 'description' => 'Liberar acesso ao QA']);

        Notification::assertSentTo($responsible, CeremonyActionNotification::class, fn (CeremonyActionNotification $notification): bool => $notification->channels === ['database']
            && $notification->payload['event'] === 'assigned' && $notification->payload['description'] === 'Liberar acesso ao QA' && $notification->payload['actor'] === 'Rafael');
    }

    public function test_person_registering_an_action_for_themselves_is_not_warned(): void
    {
        $responsible = User::factory()->notifying()->withScreens(Screen::DailyScrum)->create();
        Notification::fake();

        $this->actingAs($responsible);
        DailyAction::factory()->create(['responsible_id' => $responsible->id, 'opened_by' => $responsible->id]);

        Notification::assertNothingSent();
    }

    public function test_completing_a_daily_action_warns_the_responsible_and_who_opened_it_by_email_when_chosen(): void
    {
        $responsible = User::factory()->notifying(['channel' => 'email', 'email_frequency' => 'each'])->withScreens(Screen::DailyScrum)->create();
        $opener = User::factory()->notifying()->withScreens(Screen::DailyScrum)->create();
        $closer = User::factory()->create();
        $action = DailyAction::factory()->create(['responsible_id' => $responsible->id, 'opened_by' => $opener->id]);
        Notification::fake();

        $this->actingAs($closer);
        $action->update(['status' => DailyAction::DONE, 'closed_at' => now(), 'closed_by' => $closer->id, 'resolution' => 'Feito']);

        Notification::assertSentTo($responsible, CeremonyActionNotification::class, fn (CeremonyActionNotification $notification): bool => $notification->channels === ['mail'] && $notification->payload['event'] === 'completed');
        Notification::assertSentTo($opener, CeremonyActionNotification::class, fn (CeremonyActionNotification $notification): bool => $notification->channels === ['database']);
    }

    public function test_ceremony_warnings_turned_off_or_without_the_screen_are_not_sent(): void
    {
        $withoutToggle = User::factory()->notifying(['events' => ['ceremonies' => false]])->withScreens(Screen::SprintRetrospective)->create();
        $withoutScreen = User::factory()->notifying()->withScreens(Screen::Dashboard)->create();
        Notification::fake();

        RetrospectiveAction::factory()->create(['responsible_id' => $withoutToggle->id]);
        RetrospectiveAction::factory()->create(['responsible_id' => $withoutScreen->id]);

        Notification::assertNothingSent();
    }

    public function test_open_retro_actions_get_a_reminder_the_day_before_and_on_the_due_date(): void
    {
        $this->travelTo(now('America/Sao_Paulo')->setTime(8, 0));
        $responsible = User::factory()->notifying()->withScreens(Screen::SprintRetrospective)->create();
        $tomorrow = RetrospectiveAction::factory()->create(['responsible_id' => $responsible->id, 'due_date' => now('America/Sao_Paulo')->addDay()->toDateString()]);
        $today = RetrospectiveAction::factory()->create(['responsible_id' => $responsible->id, 'due_date' => now('America/Sao_Paulo')->toDateString()]);
        RetrospectiveAction::factory()->done()->create(['responsible_id' => $responsible->id, 'due_date' => now('America/Sao_Paulo')->toDateString()]);
        RetrospectiveAction::factory()->create(['responsible_id' => $responsible->id, 'due_date' => now('America/Sao_Paulo')->addDays(5)->toDateString()]);
        Notification::fake();

        $sent = app(CeremonyActionNotifier::class)->dueReminders();

        $this->assertSame(2, $sent);
        Notification::assertSentTo($responsible, CeremonyActionNotification::class, fn (CeremonyActionNotification $notification): bool => $notification->payload['action_id'] === $tomorrow->id && $notification->payload['event'] === 'due_tomorrow');
        Notification::assertSentTo($responsible, CeremonyActionNotification::class, fn (CeremonyActionNotification $notification): bool => $notification->payload['action_id'] === $today->id && $notification->payload['event'] === 'due_today');
    }
}
