<?php

namespace Tests\Feature;

use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Notifications\FormSubmissionNotification;
use App\PublicForm;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicFormTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{PublicForm}>
     */
    public static function forms(): array
    {
        return ['demanda' => [PublicForm::Demand], 'suporte' => [PublicForm::Support], 'roadmap' => [PublicForm::Roadmap]];
    }

    #[DataProvider('forms')]
    public function test_form_opens_without_login(PublicForm $form): void
    {
        $this->get(route('forms.create', $form))
            ->assertOk()
            ->assertSee($form->title())
            ->assertSee('name="website"', false);
    }

    public function test_unknown_form_is_not_found(): void
    {
        $this->get('/formularios/qualquer')->assertNotFound();
    }

    public function test_valid_demand_creates_a_new_task_in_the_funnel_with_requester_and_form_history(): void
    {
        $response = $this->post(route('forms.store', PublicForm::Demand), $this->demand());

        $task = Task::query()->sole();
        $response->assertRedirect(route('forms.sent', PublicForm::Demand))->assertSessionHas('public-form-protocol', $task->id);
        $this->assertSame(TaskBoard::Funnel, $task->board);
        $this->assertSame(['Novo', 'Demanda', 'Alta', 'ACME'], [$task->status, $task->type, $task->priority, $task->client]);
        $this->assertSame(['Ana Souza', 'ana@cliente.com'], [$task->requester_name, $task->requester_email]);
        $this->assertNull($task->created_by);
        $this->assertStringStartsWith('Exportar a lista de veículos.', (string) $task->description);
        $this->assertStringContainsString('Quem é afetado?: Clientes, Filiais', (string) $task->description);
        $this->assertStringContainsString('Tipo: Melhoria', (string) $task->description);
        $this->assertSame('Cadastro', $task->module);

        $event = $task->events()->sole();
        $this->assertSame(['created', 'form', null], [$event->field, $event->source, $event->user_id]);
    }

    public function test_confirmation_shows_the_protocol(): void
    {
        $this->followingRedirects()->post(route('forms.store', PublicForm::Support), $this->support())
            ->assertOk()
            ->assertSee('Protocolo #'.Task::query()->sole()->id);
    }

    public function test_support_and_roadmap_enter_the_funnel_with_their_own_type(): void
    {
        $this->post(route('forms.store', PublicForm::Support), $this->support())->assertRedirect();
        $this->post(route('forms.store', PublicForm::Roadmap), [
            'title' => 'App do motorista offline', 'requester_name' => 'Caio', 'requester_email' => 'caio@yuv.com.br',
            'priority' => 'Média', 'desired_date' => '2027-03-01', 'description' => 'Rodar sem sinal.', 'requirements' => 'Sincronizar depois.',
        ])->assertRedirect();

        $tasks = Task::query()->orderBy('id')->get();
        $this->assertSame([['funil', 'Suporte', 'Novo'], ['funil', 'Roadmap', 'Novo']], $tasks->map(fn (Task $task): array => [$task->board->value, $task->type, $task->status])->all());
        $this->assertSame('Sincronizar depois.', $tasks[1]->requirements);
        $this->assertStringContainsString('Data desejada: 01/03/2027', (string) $tasks[1]->description);
    }

    public function test_with_tasks_in_metrics_support_goes_to_the_current_sprint_backlog_like_the_new_ticket_and_demand_stays_in_the_funnel(): void
    {
        config(['metrics.tasks_source' => 'metrics']);
        $sprint = Sprint::factory()->create(['starts_on' => now()->subDay(), 'ends_on' => now()->addDays(5)]);
        foreach (['status' => ['Pronto para começar', 'backlog'], 'planned' => ['Planejada', 'Não planejada'], 'priority' => ['Baixa', 'Alta', 'Critica']] as $field => $labels) {
            TaskFieldOption::query()->where(['field' => $field, 'board' => TaskBoard::Tasks->value])->delete();
            foreach ($labels as $label) {
                TaskFieldOption::factory()->create(['field' => $field, 'board' => TaskBoard::Tasks->value, 'label' => $label]);
            }
        }

        $this->post(route('forms.store', PublicForm::Support), [...$this->support(), 'priority' => 'Crítica'])->assertRedirect(route('forms.sent', PublicForm::Support));
        $this->post(route('forms.store', PublicForm::Demand), $this->demand())->assertRedirect();

        [$ticket, $demand] = Task::query()->orderBy('id')->get();
        $this->assertSame(
            [TaskBoard::Tasks, 'backlog', 'Suporte', 'Não planejada', 'Critica', 'ACME'],
            [$ticket->board, $ticket->status, $ticket->type, $ticket->planned, $ticket->priority, $ticket->client],
        );
        $this->assertSame([$sprint->id], $ticket->sprints()->pluck('sprints.id')->all());
        $this->assertSame([['created', 'form'], ['sprints', 'form'], ['comment', 'form']], $ticket->events()->orderBy('id')->get()->map(fn ($event): array => [$event->field, $event->source])->all());
        $this->assertSame([TaskBoard::Funnel, 'Novo'], [$demand->board, $demand->status]);
    }

    public function test_with_tasks_in_metrics_support_opens_with_the_initial_comment_holding_client_description_and_attachments(): void
    {
        config(['metrics.tasks_source' => 'metrics']);

        $this->post(route('forms.store', PublicForm::Support), [...$this->support(), 'attachments' => [UploadedFile::fake()->createWithContent('erro.txt', 'falhou')]])
            ->assertRedirect(route('forms.sent', PublicForm::Support));

        $comment = Task::query()->sole()->comments()->sole();
        $attachment = TaskAttachment::query()->sole();
        $this->assertSame(['Bruno', null], [$comment->author_name, $comment->user_id]);
        $this->assertSame("Chamado aberto pelo formulário público de suporte.\nCliente: ACME\n\nDesde ontem o relatório de viagens fica em branco.", $comment->body);
        $this->assertSame([$comment->id, 'erro.txt'], [$attachment->task_comment_id, $attachment->name]);
    }

    public function test_missing_answers_and_unknown_options_are_rejected(): void
    {
        $this->from(route('forms.create', PublicForm::Demand))
            ->post(route('forms.store', PublicForm::Demand), [...$this->demand(), 'title' => '', 'requester_email' => 'nao-e-email', 'priority' => 'Urgentíssima', 'affected' => ['Marte']])
            ->assertRedirect(route('forms.create', PublicForm::Demand))
            ->assertSessionHasErrors(['title', 'requester_email', 'priority', 'affected.0']);

        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_attachments_are_saved_with_the_task(): void
    {
        $this->post(route('forms.store', PublicForm::Support), [...$this->support(), 'attachments' => [UploadedFile::fake()->createWithContent('erro.txt', 'falhou')]])
            ->assertRedirect(route('forms.sent', PublicForm::Support));

        $attachment = TaskAttachment::query()->sole();
        $this->assertSame([Task::query()->sole()->id, 'erro.txt', 'falhou', 6], [$attachment->task_id, $attachment->name, Storage::disk('attachments')->get($attachment->path), $attachment->size]);
    }

    public function test_attachment_over_the_limit_is_rejected(): void
    {
        $tooBig = UploadedFile::fake()->create('video.mp4', TaskAttachment::PUBLIC_MAX_KILOBYTES + 1, 'video/mp4');

        $this->post(route('forms.store', PublicForm::Support), [...$this->support(), 'attachments' => [$tooBig]])
            ->assertSessionHasErrors('attachments.0');

        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseCount('task_attachments', 0);
    }

    public function test_filled_honeypot_discards_the_submission(): void
    {
        Notification::fake();

        $this->post(route('forms.store', PublicForm::Demand), [...$this->demand(), 'website' => 'http://spam.example'])
            ->assertRedirect(route('forms.sent', PublicForm::Demand))
            ->assertSessionMissing('public-form-protocol');

        $this->assertDatabaseCount('tasks', 0);
        Notification::assertNothingSent();
    }

    public function test_submissions_are_limited_per_ip(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->post(route('forms.store', PublicForm::Support), $this->support())->assertRedirect();
        }

        $this->post(route('forms.store', PublicForm::Support), $this->support())->assertTooManyRequests();
        $this->assertDatabaseCount('tasks', 5);
    }

    public function test_funnel_watchers_are_notified_in_the_bell(): void
    {
        Notification::fake();
        $watcher = User::factory()->canUpdateItems()->notifying()->create();
        $emailOnly = User::factory()->canUpdateItems()->notifying(['channel' => 'email'])->create();
        $withoutPermission = User::factory()->notifying()->create();

        $this->post(route('forms.store', PublicForm::Demand), $this->demand())->assertRedirect();

        $task = Task::query()->sole();
        Notification::assertSentTo($watcher, FormSubmissionNotification::class, fn (FormSubmissionNotification $notice): bool => $notice->task->is($task)
            && $notice->toArray($watcher)['title'] === 'Nova demanda pelo formulário'
            && $notice->toArray($watcher)['url'] === url('/tarefas').'?task='.$task->id);
        Notification::assertNotSentTo([$emailOnly, $withoutPermission], FormSubmissionNotification::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function demand(): array
    {
        return [
            'title' => 'Exportar veículos em Excel', 'requester_name' => 'Ana Souza', 'requester_email' => 'Ana@Cliente.com', 'client' => 'ACME',
            'origin' => 'Cliente', 'category' => 'Melhoria', 'module' => 'Cadastro', 'priority' => 'Alta', 'affected' => ['Clientes', 'Filiais'],
            'motivation' => 'Retenção', 'description' => 'Exportar a lista de veículos.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function support(): array
    {
        return [
            'title' => 'Relatório não carrega', 'requester_name' => 'Bruno', 'requester_email' => 'bruno@cliente.com', 'client' => 'ACME',
            'module' => 'Relatórios', 'priority' => 'Alta', 'description' => 'Desde ontem o relatório de viagens fica em branco.',
        ];
    }
}
