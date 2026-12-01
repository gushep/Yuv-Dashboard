<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\TestEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class NotificationPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private const PAYLOAD = [
        'enabled' => '1', 'channel' => 'both', 'events' => ['status' => '1', 'changes' => '0', 'comments' => '1', 'assigned' => '1', 'ceremonies' => '1'],
        'email_scope' => 'all', 'email_frequency' => 'daily', 'digest_hour' => '12', 'email_comments' => '0',
    ];

    public function test_notifications_start_off(): void
    {
        $this->assertFalse(User::factory()->create()->notificationPreferences()->enabled);
    }

    public function test_preferences_are_saved_and_count_from_the_moment_they_are_turned_on(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();

        $this->actingAs($user)->put(route('notifications.preferences.update'), self::PAYLOAD)->assertRedirect(route('notifications.preferences'));

        $preferences = $user->fresh()->notificationPreferences();
        $this->assertTrue($preferences->wantsPlatform());
        $this->assertTrue($preferences->wantsDigest());
        $this->assertTrue($preferences->emailsAllTasks());
        $this->assertFalse($preferences->wantsEvent('changes'));
        $this->assertFalse($preferences->emailComments);
        $this->assertSame(12, $preferences->digestHour);
        $this->assertSame(now()->toIso8601String(), $preferences->enabledAt->toIso8601String());
    }

    public function test_invalid_channel_is_refused(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put(route('notifications.preferences.update'), [...self::PAYLOAD, 'channel' => 'whatsapp'])->assertSessionHasErrors('channel');
        $this->assertNull($user->fresh()->notification_settings);
    }

    public function test_preferences_page_explains_who_receives_what(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('notifications.preferences'))->assertOk()
            ->assertSee('Todas as tasks do quadro Tarefas')->assertSee('Só as tasks em que estou envolvido')->assertSee('Ações da Daily e da Retrospectiva')
            ->assertSee('Vincule sua pessoa do Monday');
    }

    public function test_test_email_is_sent_to_the_person(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('notifications.preferences.test'))->assertSessionHas('status');

        Notification::assertSentTo($user, TestEmailNotification::class);
    }

    public function test_stop_receiving_keeps_only_the_bell_for_who_had_both(): void
    {
        $user = User::factory()->notifying(['channel' => 'both'])->create();

        $this->get(URL::signedRoute('notifications.unsubscribe', ['user' => $user->id]))->assertOk()->assertSee('Os avisos continuam só no sininho');

        $preferences = $user->fresh()->notificationPreferences();
        $this->assertTrue($preferences->wantsPlatform());
        $this->assertFalse($preferences->wantsEmail());
    }

    public function test_stop_receiving_turns_notifications_off_for_email_only(): void
    {
        $user = User::factory()->notifying(['channel' => 'email'])->create();

        $this->get(URL::signedRoute('notifications.unsubscribe', ['user' => $user->id]))->assertOk();

        $this->assertFalse($user->fresh()->notificationPreferences()->enabled);
    }

    public function test_stop_receiving_link_without_signature_is_refused(): void
    {
        $user = User::factory()->notifying(['channel' => 'email'])->create();

        $this->get(route('notifications.unsubscribe', ['user' => $user->id]))->assertForbidden();
        $this->assertTrue($user->fresh()->notificationPreferences()->enabled);
    }
}
