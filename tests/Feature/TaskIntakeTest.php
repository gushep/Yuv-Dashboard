<?php

namespace Tests\Feature;

use App\Jobs\MirrorTaskToMonday;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Screen;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Botões Nova Demanda e Novo Ticket com METRICS_TASKS_SOURCE=metrics: a demanda nasce no Funil e o ticket em Tarefas
 * (como no Monday), sem chamar o Monday. Com o padrão (monday), FeatureRequestTest e SupportTicketTest cobrem o comportamento de sempre.
 */
class TaskIntakeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['metrics.tasks_source' => 'metrics']);
        Http::preventStrayRequests();
    }

    public function test_demand_options_come_from_the_public_demand_form_without_calling_monday(): void
    {
        Task::factory()->create(['client' => 'WISEVIA']);

        $this->actingAs($this->requester())->getJson('/api/feature-requests/options')->assertOk()
            ->assertJsonPath('status', 'Novo')
            ->assertJsonPath('source', 'metrics')
            ->assertJsonPath('type', ['Feature', 'Melhoria', 'Relatório', 'Ideia', 'Homologação'])
            ->assertJsonPath('severity', ['Baixa', 'Média', 'Alta', 'Muito Alta', 'Crítico'])
            ->assertJsonPath('clients', ['WISEVIA']);
        Http::assertNothingSent();
    }

    public function test_demand_is_created_in_the_funnel_with_the_form_fields_and_author(): void
    {
        $user = $this->requester();

        $response = $this->actingAs($user)->postJson('/api/feature-requests', $this->demand())->assertOk()
            ->assertJsonPath('saved', true)->assertJsonPath('source', 'metrics');

        $task = Task::query()->findOrFail($response->json('taskId'));
        $this->assertSame((string) $task->id, $response->json('id'));
        $this->assertSame(TaskBoard::Funnel, $task->board);
        $this->assertSame(['Novo', 'Demanda', 'Alta', 'ARQIA', 'Ana Produto', $user->email, $user->id],
            [$task->status, $task->type, $task->priority, $task->client, $task->requester_name, $task->requester_email, $task->created_by]);
        $this->assertStringContainsString('Origem: Cliente', (string) $task->description);
        $this->assertSame('Relatórios', $task->module);
        $this->assertStringContainsString('Módulo: Relatórios', (string) $task->description);
        $this->assertStringContainsString('Quem é afetado?: Base Toda, Motoristas', (string) $task->description);
        $this->assertDatabaseHas('task_events', ['task_id' => $task->id, 'field' => 'created', 'user_id' => $user->id, 'source' => 'metrics']);
        Http::assertNothingSent();
    }

    public function test_demand_takes_the_funnel_type_and_priority_options_so_they_reach_the_backlog(): void
    {
        foreach (['type' => ['Feature', 'Melhoria', 'Relatorio'], 'priority' => ['Alta', 'Critico']] as $field => $labels) {
            foreach ($labels as $label) {
                TaskFieldOption::factory()->create(['field' => $field, 'board' => TaskBoard::Funnel->value, 'label' => $label]);
            }
        }
        $this->actingAs($this->requester());

        $report = Task::query()->findOrFail($this->postJson('/api/feature-requests', [...$this->demand(), 'type' => 'Relatório', 'severity' => 'Crítico'])->assertOk()->json('taskId'));
        $idea = Task::query()->findOrFail($this->postJson('/api/feature-requests', [...$this->demand(), 'type' => 'Ideia'])->assertOk()->json('taskId'));

        $this->assertSame(['Relatorio', 'Critico'], [$report->type, $report->priority]);
        $this->assertSame(['Demanda', 'Alta'], [$idea->type, $idea->priority]);
    }

    public function test_demand_with_an_option_outside_the_form_is_refused(): void
    {
        $this->actingAs($this->requester())->postJson('/api/feature-requests', [...$this->demand(), 'origin' => 'Inventada'])
            ->assertUnprocessable()->assertJsonPath('error', 'Origem inválido(a) para o Funil.');

        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_evidence_goes_to_task_attachments_only_for_demands_opened_in_the_session(): void
    {
        $user = $this->requester();
        $other = Task::factory()->inBoard(TaskBoard::Funnel)->create();
        $id = $this->actingAs($user)->postJson('/api/feature-requests', $this->demand())->json('taskId');

        $this->post("/api/feature-requests/{$id}/files", ['file' => UploadedFile::fake()->createWithContent('print.txt', 'evidencia')], ['Accept' => 'application/json'])
            ->assertOk();
        $this->post("/api/feature-requests/{$other->id}/files", ['file' => UploadedFile::fake()->createWithContent('x.txt', 'x')], ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->assertDatabaseHas('task_attachments', ['task_id' => $id, 'name' => 'print.txt', 'user_id' => $user->id]);
        $this->assertSame('evidencia', Storage::disk('attachments')->get(TaskAttachment::query()->where('task_id', $id)->sole()->path));
        $this->assertDatabaseMissing('task_attachments', ['task_id' => $other->id]);
    }

    public function test_support_ticket_is_created_in_tasks_like_on_monday_in_the_current_sprint(): void
    {
        Notification::fake();
        $sprint = Sprint::factory()->create(['number' => 18, 'starts_on' => now()->subDay(), 'ends_on' => now()->addDays(5)]);
        $this->fieldOptions('status', ['Pronto para começar', 'backlog', 'Em progresso']);
        $this->fieldOptions('planned', ['Planejada', 'Não planejada']);
        $user = $this->requester();

        $response = $this->actingAs($user)->postJson('/api/tickets', [
            'title' => 'Relatório não carrega', 'description' => 'Desde ontem.', 'priority' => 'Alta', 'client' => 'ARQIA',
        ])->assertOk()->assertJsonPath('sprint', ['number' => 18, 'name' => $sprint->name])->assertJsonPath('warning', null);
        $id = $response->json('taskId');
        $comment = $response->json('commentId');

        $this->post("/api/tickets/{$id}/comments/{$comment}/files", ['file' => UploadedFile::fake()->createWithContent('tela.txt', 'img')], ['Accept' => 'application/json'])
            ->assertOk();

        $this->assertDatabaseHas('tasks', [
            'id' => $id, 'board' => 'tarefas', 'type' => 'Suporte', 'status' => 'backlog', 'planned' => 'Não planejada', 'priority' => 'Alta',
            'client' => 'ARQIA', 'created_by' => $user->id,
        ]);
        $this->assertDatabaseHas('sprint_task', ['task_id' => $id, 'sprint_id' => $sprint->id]);
        $this->assertDatabaseHas('task_comments', ['id' => $comment, 'task_id' => $id, 'user_id' => $user->id, 'body' => "Ticket de suporte aberto pelo botão Novo Ticket.\nCliente: ARQIA\n\nDesde ontem."]);
        $this->assertDatabaseHas('task_attachments', ['task_id' => $id, 'task_comment_id' => $comment, 'name' => 'tela.txt']);
        Http::assertNothingSent();
    }

    public function test_support_ticket_without_a_current_sprint_has_no_sprint_and_warns(): void
    {
        Notification::fake();
        Sprint::factory()->create(['completed_at' => now()]);

        $response = $this->actingAs($this->requester())->postJson('/api/tickets', [
            'title' => 'X', 'description' => 'Y', 'priority' => 'Alta', 'client' => 'Z',
        ])->assertOk()->assertJsonPath('sprint', null)->assertJsonPath('status', 'Backlog');

        $this->assertNotNull($response->json('warning'));
        $this->assertDatabaseHas('tasks', ['id' => $response->json('taskId'), 'board' => 'tarefas', 'planned' => 'Não Planejado']);
        $this->assertDatabaseCount('sprint_task', 0);
    }

    public function test_support_attachments_only_go_to_the_initial_comment_of_tickets_opened_in_the_session(): void
    {
        Notification::fake();
        $other = TaskComment::factory()->create();
        $this->actingAs($this->requester());

        $this->post("/api/tickets/{$other->task_id}/comments/{$other->id}/files", ['file' => UploadedFile::fake()->createWithContent('x.txt', 'x')], ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->assertDatabaseCount('task_attachments', 0);
    }

    public function test_support_options_use_the_tasks_priorities_and_invalid_priority_does_not_call_monday(): void
    {
        $this->fieldOptions('priority', ['Baixa', 'Alta', 'Crítica']);
        $sprint = Sprint::factory()->create(['starts_on' => now()->subDay(), 'ends_on' => now()->addDays(5)]);

        $this->actingAs($this->requester())->getJson('/api/tickets/options')->assertOk()
            ->assertJsonPath('priorities', ['Baixa', 'Alta', 'Crítica'])->assertJsonPath('sprint.number', $sprint->number);
        $this->postJson('/api/tickets', ['title' => 'X', 'description' => 'Y', 'priority' => 'Média', 'client' => 'Z'])
            ->assertUnprocessable();

        $this->assertDatabaseCount('tasks', 0);
        Http::assertNothingSent();
    }

    public function test_mirror_is_queued_for_the_new_task_when_turned_on(): void
    {
        config(['metrics.mirror_to_monday' => true]);
        Queue::fake();

        $id = $this->actingAs($this->requester())->postJson('/api/feature-requests', $this->demand())->json('taskId');

        $this->assertDatabaseHas('task_mirror_changes', ['task_id' => $id, 'action' => 'create']);
        Queue::assertPushed(MirrorTaskToMonday::class);
    }

    /**
     * Troca as opções do campo em Tarefas (inclusive as que vêm das migrations) pelas informadas.
     *
     * @param  list<string>  $labels
     */
    private function fieldOptions(string $field, array $labels): void
    {
        TaskFieldOption::query()->where(['field' => $field, 'board' => TaskBoard::Tasks->value])->delete();
        foreach ($labels as $position => $label) {
            TaskFieldOption::factory()->create(['field' => $field, 'board' => TaskBoard::Tasks->value, 'label' => $label, 'position' => $position]);
        }
    }

    private function requester(): User
    {
        return User::factory()->withScreens(Screen::Firefighter)->canCreateTickets()->create();
    }

    /**
     * @return array<string, mixed>
     */
    private function demand(): array
    {
        return [
            'title' => 'Filtro por modelo de equipamento', 'requester' => 'Ana Produto', 'client' => 'ARQIA', 'origin' => 'Cliente',
            'type' => 'Feature', 'module' => 'Relatórios', 'description' => 'Filtrar por modelo.', 'affected' => ['Base Toda', 'Motoristas'],
            'solution' => '', 'requirements' => '', 'motivation' => 'Retenção', 'mrr' => '', 'severity' => 'Alta',
        ];
    }
}
