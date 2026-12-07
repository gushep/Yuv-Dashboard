<?php

namespace Tests\Feature;

use App\Jobs\MirrorTaskToMonday;
use App\Models\MondayConnection;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\TaskMirrorChange;
use App\Models\User;
use App\Services\MondayMirror;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MondayMirrorTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const COLUMNS = [
        ['id' => 'name', 'title' => 'Nome', 'type' => 'name', 'settings_str' => '{}'],
        ['id' => 'task_status', 'title' => 'Status', 'type' => 'status', 'settings_str' => '{"labels":{"0":"Backlog","1":"Em progresso","2":"Feito"}}'],
        ['id' => 'task_priority', 'title' => 'Prioridade', 'type' => 'status', 'settings_str' => '{"labels":{"0":"Alta","1":"Média"}}'],
        ['id' => 'text_cliente', 'title' => 'Cliente', 'type' => 'text', 'settings_str' => '{}'],
    ];

    private bool $mondayDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        $connection = MondayConnection::current();
        $connection->board_id = '123';
        $connection->token = 'token-secreto';
        $connection->column_map = ['Status' => 'task_status', 'Prioridade' => 'task_priority'];
        $connection->save();
        config(['metrics.mirror_to_monday' => true]);
    }

    public function test_nothing_is_queued_or_sent_while_the_mirror_is_off(): void
    {
        $this->fakeMonday();
        config(['metrics.mirror_to_monday' => false]);

        $task = Task::factory()->create();
        $task->update(['status' => 'Feito']);
        TaskComment::factory()->for($task)->create();

        Http::assertNothingSent();
        $this->assertDatabaseEmpty('task_mirror_changes');
    }

    public function test_changes_of_one_task_are_queued_with_the_changed_fields_merged(): void
    {
        $task = Task::factory()->create(['monday_item_id' => '555']);
        Queue::fake([MirrorTaskToMonday::class]);

        $task->update(['status' => 'Feito', 'priority' => 'Alta']);

        Queue::assertPushed(MirrorTaskToMonday::class, fn (MirrorTaskToMonday $job): bool => $job->taskId === $task->id);
        $this->assertSame(['status', 'priority'], TaskMirrorChange::query()->sole()->fields);
    }

    public function test_only_the_changed_fields_go_to_the_card(): void
    {
        $task = MondayMirror::withoutMirroring(fn () => Task::factory()->create(['monday_item_id' => '555']));
        $this->fakeMonday();

        $task->update(['status' => 'Feito', 'client' => 'ACME']);

        $sent = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $request): bool => str_contains($request['query'], 'change_multiple_column_values'))
            ->reduce(fn (array $values, Request $request): array => [...$values, ...json_decode($request['variables']['values'], true)], []);
        $this->assertSame(['task_status' => ['label' => 'Feito'], 'text_cliente' => 'ACME'], $sent);
        $this->assertDatabaseEmpty('task_mirror_changes');
    }

    public function test_imported_changes_are_not_mirrored(): void
    {
        $task = MondayMirror::withoutMirroring(fn () => Task::factory()->create(['monday_item_id' => '555']));
        $this->fakeMonday();

        $task->recordEvent('status', 'Backlog', 'Feito', source: 'import');
        $task->recordEvent('status', 'Feito', 'Backlog', source: 'monday');
        MondayMirror::withoutMirroring(fn () => $task->update(['status' => 'Feito']));

        Http::assertNothingSent();
        $this->assertDatabaseEmpty('task_mirror_changes');
    }

    public function test_new_task_creates_the_card_and_keeps_its_id_without_mirroring_again(): void
    {
        $this->fakeMonday();

        $task = Task::factory()->create(['name' => 'Nova tela', 'status' => 'Backlog', 'client' => 'ACME']);

        $this->assertSame('777', $task->fresh()->monday_item_id);
        $mutations = collect(Http::recorded())->map(fn (array $pair): string => (string) $pair[0]['query'])->filter(fn (string $query): bool => str_contains($query, 'mutation'));
        $this->assertCount(1, $mutations);
        Http::assertSent(fn (Request $request): bool => str_contains($request['query'], 'create_item')
            && $request['variables']['board'] === '123' && $request['variables']['name'] === 'Nova tela'
            && json_decode($request['variables']['values'], true) === ['task_status' => ['label' => 'Backlog'], 'task_priority' => ['label' => 'Média'], 'text_cliente' => 'ACME']);
        $this->assertDatabaseEmpty('task_mirror_changes');
    }

    public function test_archiving_or_deleting_a_task_archives_the_card(): void
    {
        [$archived, $deleted] = MondayMirror::withoutMirroring(fn () => [
            Task::factory()->create(['monday_item_id' => '555']), Task::factory()->create(['monday_item_id' => '556']),
        ]);
        $this->fakeMonday();

        $archived->update(['archived_at' => now()]);
        $deleted->delete();

        foreach (['555', '556'] as $itemId) {
            Http::assertSent(fn (Request $request): bool => str_contains($request['query'], 'archive_item') && $request['variables']['item'] === $itemId);
        }
        $this->assertDatabaseEmpty('task_mirror_changes');
    }

    public function test_new_comment_is_published_on_the_card_and_keeps_the_update_id(): void
    {
        $task = MondayMirror::withoutMirroring(fn () => Task::factory()->create(['monday_item_id' => '555']));
        $author = User::factory()->create(['name' => 'Bruno']);
        $this->fakeMonday();

        $comment = TaskComment::factory()->for($task)->for($author)->create(['body' => 'Revisar com @[Ana](user:99) hoje']);

        $this->assertSame('9001', $comment->fresh()->monday_update_id);
        Http::assertSent(fn (Request $request): bool => str_contains($request['query'], 'create_update')
            && $request['variables']['item'] === '555'
            && str_contains($request['variables']['body'], 'Revisar com @Ana hoje')
            && str_contains($request['variables']['body'], 'Enviado por Bruno'));
    }

    public function test_failure_is_recorded_and_the_retry_command_sends_it_again(): void
    {
        $task = MondayMirror::withoutMirroring(fn () => Task::factory()->create(['monday_item_id' => '555']));
        $this->fakeMonday();
        $this->mondayDown = true;

        $task->update(['status' => 'Feito']);

        $pending = TaskMirrorChange::query()->sole();
        $this->assertSame(1, $pending->attempts);
        $this->assertStringContainsString('HTTP 500', (string) $pending->last_error);

        $this->mondayDown = false;
        $this->artisan('metrics:mirror-retry', ['--failed' => true])->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => str_contains($request['query'], 'change_multiple_column_values')
            && json_decode($request['variables']['values'], true) === ['task_status' => ['label' => 'Feito']]);
        $this->assertDatabaseEmpty('task_mirror_changes');
    }

    /** Monday falso: responde às leituras de quadro e card e às mutações do espelho; com $mondayDown, as alterações dão HTTP 500. */
    private function fakeMonday(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.monday.com/v2' => function (Request $request) {
            $query = (string) $request['query'];
            $variables = $request['variables'];
            if ($this->mondayDown && str_contains($query, 'mutation')) {
                return Http::response(['errors' => [['message' => 'Erro interno']]], 500);
            }

            return Http::response(['data' => match (true) {
                str_contains($query, 'create_item') => ['create_item' => ['id' => '777', 'url' => '']],
                str_contains($query, 'change_multiple_column_values') => ['change_multiple_column_values' => ['id' => $variables['item']]],
                str_contains($query, 'archive_item') => ['archive_item' => ['id' => $variables['item']]],
                str_contains($query, 'create_update') => ['create_update' => ['id' => '9001']],
                str_contains($query, 'boards(ids') => ['boards' => [['columns' => self::COLUMNS]]],
                default => ['items' => [['id' => $variables['ids'][0], 'name' => 'Card', 'board' => ['id' => '123', 'name' => 'Tarefas', 'columns' => self::COLUMNS]]]],
            }]);
        }]);
    }
}
