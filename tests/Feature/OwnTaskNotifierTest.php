<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskActivityNotification;
use App\Notifications\TaskChangesMail;
use App\PublicForm;
use App\Screen;
use App\Services\OwnTaskNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OwnTaskNotifierTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Pessoa com a tela Tarefas, "Atualizar cards" e notificações ligadas.
     *
     * @param  array<string, mixed>  $settings
     */
    private function person(string $name, array $settings = []): User
    {
        return User::factory()->withScreens(Screen::RawData)->canUpdateItems()->notifying($settings)->create(['name' => $name]);
    }

    public function test_status_change_notifies_the_involved_people_but_not_the_author_nor_outsiders(): void
    {
        Notification::fake();
        $author = $this->person('Autor');
        $assignee = $this->person('Bruno');
        $outsider = $this->person('Carla');
        $task = Task::factory()->create(['name' => 'Relatório de jornada', 'status' => 'Backlog']);
        $task->assignees()->sync([$assignee->id]);

        $this->actingAs($author)->patchJson("/api/tasks/{$task->id}", ['status' => 'Em progresso'])->assertOk();
        Notification::assertSentTo($assignee, TaskActivityNotification::class, fn (TaskActivityNotification $notification): bool => $notification->change['kind'] === 'status'
            && $notification->change['from'] === 'Backlog' && $notification->change['to'] === 'Em progresso'
            && $notification->change['actor'] === 'Autor' && $notification->change['task_id'] === $task->id
            && $notification->change['item_url'] === url('/tarefas').'?task='.$task->id);
        Notification::assertNotSentTo([$author, $outsider], TaskActivityNotification::class);
    }

    public function test_fields_saved_together_become_one_notice_and_one_email_and_the_new_assignee_is_told_apart(): void
    {
        Notification::fake();
        $author = $this->person('Autor');
        $assignee = $this->person('Bruno', ['channel' => 'both']);
        $newcomer = $this->person('Dani');
        $task = Task::factory()->create(['status' => 'Backlog', 'priority' => 'Média']);
        $task->assignees()->sync([$assignee->id]);

        $this->actingAs($author)->patchJson("/api/tasks/{$task->id}", [
            'status' => 'Em progresso', 'priority' => 'Alta', 'assignees' => [$assignee->id, $newcomer->id],
        ])->assertOk();

        Notification::assertSentToTimes($assignee, TaskActivityNotification::class, 1);
        Notification::assertSentTo($assignee, TaskActivityNotification::class, fn (TaskActivityNotification $notification): bool => $notification->change['kind'] === 'changes'
            && str_contains($notification->change['text'], 'Status: Backlog → Em progresso') && str_contains($notification->change['text'], 'Prioridade: Média → Alta'));
        Notification::assertSentToTimes($assignee, TaskChangesMail::class, 1);
        Notification::assertSentTo($assignee, TaskChangesMail::class, fn (TaskChangesMail $mail): bool => count($mail->changes) === 3 && $mail->involved);
        Notification::assertSentTo($newcomer, TaskActivityNotification::class, fn (TaskActivityNotification $notification): bool => $notification->change['kind'] === 'assigned');
    }

    public function test_preferences_decide_the_channel_the_scope_and_the_kind_of_notice(): void
    {
        Notification::fake();
        $author = $this->person('Autor');
        $noStatus = $this->person('Sem status', ['events' => ['status' => false]]);
        $digestOnly = $this->person('Resumo', ['channel' => 'email', 'email_frequency' => 'daily']);
        $allTasks = $this->person('Todas', ['channel' => 'both', 'email_scope' => 'all']);
        $task = Task::factory()->create(['status' => 'Backlog']);
        $task->assignees()->sync([$noStatus->id, $digestOnly->id]);

        $this->actingAs($author)->patchJson("/api/tasks/{$task->id}", ['status' => 'Em progresso'])->assertOk();

        Notification::assertNotSentTo([$noStatus, $digestOnly], TaskActivityNotification::class);
        Notification::assertNotSentTo([$noStatus, $digestOnly], TaskChangesMail::class);
        Notification::assertNotSentTo($allTasks, TaskActivityNotification::class);
        Notification::assertSentTo($allTasks, TaskChangesMail::class, fn (TaskChangesMail $mail): bool => ! $mail->involved);
    }

    public function test_archiving_and_moving_notify_with_their_own_titles(): void
    {
        Notification::fake();
        $author = $this->person('Autor');
        $assignee = $this->person('Bruno');
        $task = Task::factory()->create();
        $task->assignees()->sync([$assignee->id]);

        $this->actingAs($author)->postJson("/api/tasks/{$task->id}/archive")->assertOk();

        Notification::assertSentTo($assignee, TaskActivityNotification::class, fn (TaskActivityNotification $notification): bool => $notification->change['kind'] === 'archived'
            && $notification->toArray($assignee)['title'] === 'Task arquivada');
    }

    public function test_import_and_monday_history_never_notifies(): void
    {
        Notification::fake();
        $assignee = $this->person('Bruno', ['channel' => 'both']);
        $task = Task::factory()->create();
        $task->assignees()->sync([$assignee->id]);
        $task->recordEvent('status', 'Backlog', 'Em progresso', source: 'import');
        $task->recordEvent('status', 'Em progresso', 'QA', source: 'monday');

        app(OwnTaskNotifier::class)->flush();

        Notification::assertNothingSent();
    }

    public function test_mirrored_card_of_the_tasks_board_is_left_to_the_monday_log(): void
    {
        Notification::fake();
        Queue::fake();
        config(['metrics.mirror_to_monday' => true]);
        $author = $this->person('Autor');
        $assignee = $this->person('Bruno');
        $mirrored = Task::factory()->create(['monday_item_id' => '901']);
        $mirrored->assignees()->sync([$assignee->id]);

        $this->actingAs($author)->patchJson("/api/tasks/{$mirrored->id}", ['status' => 'Em progresso'])->assertOk();

        Notification::assertNothingSent();
    }

    public function test_support_ticket_from_the_public_form_posts_the_new_ticket_card_to_bombeiro(): void
    {
        Notification::fake();
        config(['services.notifier.url' => 'http://notifier.test', 'services.notifier.destination' => 'bombeiro']);
        Http::preventStrayRequests();
        Http::fake(['notifier.test/*' => Http::response(['ok' => true], 201)]);

        $this->post(route('forms.store', PublicForm::Support), [
            'title' => 'Relatório não carrega', 'requester_name' => 'Bruno', 'requester_email' => 'bruno@cliente.com', 'client' => 'ACME',
            'module' => 'Relatórios', 'priority' => 'Alta', 'description' => 'Desde ontem o relatório de viagens fica em branco.',
        ])->assertRedirect();

        $task = Task::query()->sole();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === "http://notifier.test/v1/messages/bombeiro/metrics.task.{$task->id}"
            && $request['title'] === 'Novo ticket: Relatório não carrega' && $request['mention'] === true
            && in_array(['name' => 'Aberto por', 'value' => 'Bruno (formulário)'], $request['facts'], true));
    }

    public function test_novo_ticket_saved_in_the_metrics_posts_the_new_ticket_card_once(): void
    {
        Notification::fake();
        config(['metrics.tasks_source' => 'metrics', 'services.notifier.url' => 'http://notifier.test', 'services.notifier.destination' => 'bombeiro']);
        Http::preventStrayRequests();
        Http::fake(['notifier.test/*' => Http::response(['ok' => true], 201)]);
        $user = User::factory()->withScreens(Screen::Firefighter)->canCreateTickets()->create(['name' => 'Davi Suporte']);

        $this->actingAs($user)->postJson('/api/tickets', [
            'title' => 'Relatório não carrega', 'description' => 'Desde ontem.', 'priority' => 'Alta', 'client' => 'ARQIA',
        ])->assertOk();

        $task = Task::query()->sole();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), "/metrics.task.{$task->id}")
            && $request['title'] === 'Novo ticket: Relatório não carrega' && $request['mention'] === true
            && in_array(['name' => 'Aberto por', 'value' => 'Davi Suporte'], $request['facts'], true));
    }

    public function test_demand_from_the_public_form_does_not_go_to_bombeiro(): void
    {
        Notification::fake();
        config(['services.notifier.url' => 'http://notifier.test', 'services.notifier.destination' => 'bombeiro']);
        Http::fake();

        $this->post(route('forms.store', PublicForm::Demand), [
            'title' => 'Exportar veículos em Excel', 'requester_name' => 'Ana Souza', 'requester_email' => 'ana@cliente.com', 'client' => 'ACME',
            'origin' => 'Cliente', 'category' => 'Melhoria', 'module' => 'Cadastro', 'priority' => 'Alta', 'affected' => ['Clientes'],
            'motivation' => 'Retenção', 'description' => 'Exportar a lista de veículos.',
        ])->assertRedirect();

        Http::assertNothingSent();
    }

    public function test_status_change_of_an_own_support_task_updates_its_bombeiro_card(): void
    {
        Notification::fake();
        config(['services.notifier.url' => 'http://notifier.test', 'services.notifier.destination' => 'bombeiro']);
        Http::fake(['notifier.test/*' => Http::response(['ok' => true])]);
        $author = $this->person('Davi');
        $task = Task::factory()->create(['type' => 'Suporte', 'status' => 'Backlog', 'name' => 'Erro no login']);

        $this->actingAs($author)->patchJson("/api/tasks/{$task->id}", ['status' => 'Em progresso'])->assertOk();

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), "/metrics.task.{$task->id}")
            && ($request['reply'] ?? null) === 'Status: Backlog → Em progresso · por Davi' && ! isset($request['mention']));
    }

    public function test_notice_of_an_own_task_opens_the_task_link(): void
    {
        $author = $this->person('Autor');
        $assignee = $this->person('Bruno');
        $task = Task::factory()->create();
        $task->assignees()->sync([$assignee->id]);

        $this->actingAs($author)->patchJson("/api/tasks/{$task->id}", ['status' => 'Em progresso'])->assertOk();
        $notification = $assignee->notifications()->sole();

        $this->actingAs($assignee)->getJson(route('notifications.feed'))->assertJsonPath('items.0.itemId', '');
        $this->actingAs($assignee)->get(route('notifications.open', $notification->id))->assertRedirect(url('/tarefas').'?task='.$task->id);
    }
}
