<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\TaskActivityNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NotificationCenterTest extends TestCase
{
    use RefreshDatabase;

    private const CHANGE = [
        'kind' => 'status', 'item_id' => '901', 'item_name' => 'Persistência de Filtros', 'item_url' => 'https://monday.com/boards/123/pulses/901',
        'field' => 'Status', 'from' => 'Backlog', 'to' => 'Em progresso', 'text' => '', 'actor' => 'Ana Souza', 'occurred_at' => '2026-12-01T10:00:00-03:00',
    ];

    public function test_bell_lists_only_the_person_notifications_with_the_unread_count(): void
    {
        $user = User::factory()->create();
        $user->notify(new TaskActivityNotification(self::CHANGE));
        User::factory()->create()->notify(new TaskActivityNotification([...self::CHANGE, 'item_name' => 'De outra pessoa']));

        $this->actingAs($user)->getJson(route('notifications.feed'))->assertOk()
            ->assertJsonPath('unread', 1)
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.title', 'Status alterado')
            ->assertJsonPath('items.0.subject', 'Persistência de Filtros')
            ->assertJsonPath('items.0.from', 'Backlog')
            ->assertJsonPath('items.0.to', 'Em progresso');
    }

    public function test_marking_as_read_updates_the_counter(): void
    {
        $user = User::factory()->create();
        $user->notify(new TaskActivityNotification(self::CHANGE));
        $user->notify(new TaskActivityNotification(self::CHANGE));
        $id = $user->notifications()->first()->id;

        $this->actingAs($user)->postJson(route('notifications.read', $id))->assertOk()->assertJsonPath('unread', 1);
        $this->postJson(route('notifications.read-all'))->assertOk()->assertJsonPath('unread', 0);
    }

    public function test_someone_else_notification_cannot_be_read(): void
    {
        $other = User::factory()->create();
        $other->notify(new TaskActivityNotification(self::CHANGE));

        $this->actingAs(User::factory()->create())->postJson(route('notifications.read', $other->notifications()->first()->id))->assertNotFound();
        $this->assertNull($other->notifications()->first()->read_at);
    }

    public function test_opening_a_notification_marks_it_read_and_opens_the_card_in_the_metrics_even_if_it_kept_the_monday_link(): void
    {
        $user = User::factory()->create();
        $user->notify(new TaskActivityNotification(self::CHANGE));
        $notification = $user->notifications()->first();

        $this->actingAs($user)->get(route('notifications.open', $notification->id))->assertRedirect(url('/tarefas').'?item=901');
        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_notification_can_go_back_to_unread(): void
    {
        $user = User::factory()->create();
        $user->notify(new TaskActivityNotification(self::CHANGE));
        $notification = $user->notifications()->first();
        $notification->markAsRead();

        $this->actingAs($user)->postJson(route('notifications.unread', $notification->id))->assertOk()->assertJsonPath('unread', 1);
        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_center_filters_unread_notifications(): void
    {
        $user = User::factory()->create();
        $user->notify(new TaskActivityNotification([...self::CHANGE, 'item_name' => 'Já lida']));
        $user->notifications()->first()->markAsRead();
        $user->notify(new TaskActivityNotification([...self::CHANGE, 'item_name' => 'Nova']));

        $this->actingAs($user)->get(route('notifications.index', ['filtro' => 'nao-lidas']))->assertOk()
            ->assertSee('Nova')->assertDontSee('Já lida');
    }
}
