<?php

namespace Tests\Feature;

use App\Models\ReleaseSummary;
use App\Models\Task;
use App\Models\TaskComment;
use App\Models\User;
use App\Services\SprintReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TaskMetricsReleaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_description_takes_priority_and_links_to_the_task_without_reading_monday(): void
    {
        Http::preventStrayRequests();
        $task = Task::factory()->create(['description' => '<p>Filtro por filial &amp; status.</p><p>Disponível nos relatórios.</p>']);
        TaskComment::factory()->for($task)->create(['body' => 'Corrigida a exibição dos filtros nos relatórios.']);
        ReleaseSummary::factory()->create(['item_id' => (string) $task->id, 'summary' => 'Resumo de um card do Monday.']);
        $snapshot = $this->snapshot([[
            ...$this->row($task), 'Url' => 'https://monday.com/boards/123/pulses/999',
        ]]);

        $result = app(SprintReleaseService::class)->build($snapshot, 17, '', '');

        $this->assertSame("Filtro por filial & status.\nDisponível nos relatórios.", $result['groups'][0]['items'][0]['description']);
        $this->assertSame('metrics', $result['groups'][0]['items'][0]['descriptionSource']);
        $this->assertSame('/tarefas?task='.$task->id, $result['groups'][0]['items'][0]['url']);
        $this->assertSame('metrics-descricao-ficha-extracao', $result['summaryMethod']);
        $this->assertSame(0, $result['commentsUnavailable']);
        Http::assertNothingSent();
    }

    public function test_local_comments_supply_spec_objective_and_conservative_description_and_ignore_deleted_comments(): void
    {
        Http::preventStrayRequests();
        $spec = Task::factory()->create(['name' => 'Novo filtro', 'description' => null]);
        $fixed = Task::factory()->create(['name' => 'Ordenação', 'description' => '<p></p>']);
        $author = User::factory()->create(['name' => 'Lia Silva']);
        TaskComment::factory()->for($spec)->for($author)->create([
            'body' => 'OBJETIVO Permitir que os relatórios sejam filtrados pela filial selecionada. USER STORY Como cliente, quero filtrar.',
        ]);
        TaskComment::factory()->for($fixed)->for($author)->create(['body' => 'Corrigida a ordenação dos filtros nos relatórios.']);
        $deleted = TaskComment::factory()->for($fixed)->for($author)->create(['body' => 'O problema continua e a tarefa foi reaberta.']);
        $deleted->delete();

        $result = app(SprintReleaseService::class)->build($this->snapshot([$this->row($spec), $this->row($fixed)]), 17, '', '');

        $items = collect($result['groups'][0]['items'])->keyBy('id');
        $this->assertSame('Permitir que os relatórios sejam filtrados pela filial selecionada.', $items[$spec->id]['description']);
        $this->assertSame('ficha', $items[$spec->id]['descriptionSource']);
        $this->assertSame('Corrigida a ordenação dos filtros nos relatórios.', $items[$fixed->id]['description']);
        $this->assertSame('comentario', $items[$fixed->id]['descriptionSource']);
        $this->assertSame(0, $result['commentsUnavailable']);
        Http::assertNothingSent();
    }

    public function test_local_ids_cannot_reuse_monday_summaries_or_cached_comments(): void
    {
        Http::preventStrayRequests();
        $task = Task::factory()->create(['description' => null]);
        ReleaseSummary::factory()->create(['item_id' => (string) $task->id, 'summary' => 'Resumo reservado de outro card.']);
        $snapshot = $this->snapshot([$this->row($task)]);
        $scope = hash('sha256', '123|token|'.$snapshot['syncedAt']);
        Cache::put('release-comments-'.$scope.'-'.$task->id, ['available' => true, 'comments' => [
            ['text_body' => 'Adicionada a filtragem dos eventos nos relatórios.'],
        ]], 120);

        $result = app(SprintReleaseService::class)->build($snapshot, 17, 'token', '123');

        $this->assertNull($result['groups'][0]['items'][0]['description']);
        $this->assertSame(1, $result['withoutDescription']);
        $this->assertSame(0, $result['staleSummaries']);
        Http::assertNothingSent();
    }

    public function test_local_comment_edits_are_visible_even_when_the_snapshot_timestamp_does_not_change(): void
    {
        Http::preventStrayRequests();
        $task = Task::factory()->create(['description' => null]);
        $author = User::factory()->create(['name' => 'Lia Silva']);
        $comment = TaskComment::factory()->for($task)->for($author)->create(['body' => 'Corrigida a exibição dos filtros nos relatórios.']);
        $snapshot = $this->snapshot([$this->row($task)]);
        $release = app(SprintReleaseService::class);
        $before = $release->build($snapshot, 17, '', '');

        $comment->update(['body' => 'Adicionada a ordenação dos filtros nos relatórios.']);
        $after = $release->build($snapshot, 17, '', '');

        $this->assertSame('Corrigida a exibição dos filtros nos relatórios.', $before['groups'][0]['items'][0]['description']);
        $this->assertSame('Adicionada a ordenação dos filtros nos relatórios.', $after['groups'][0]['items'][0]['description']);
        Http::assertNothingSent();
    }

    public function test_local_release_keeps_sprint_filtering_deduplication_and_type_grouping(): void
    {
        Http::preventStrayRequests();
        $task = Task::factory()->create(['name' => 'Zebra', 'description' => 'Filtro disponível.']);
        $other = Task::factory()->create(['name' => 'Alfa', 'description' => 'Ordenação disponível.']);
        $rows = [
            $this->row($task), $this->row($task), [...$this->row($task), 'Sprint' => 18],
            [...$this->row($other), 'Tipo' => 'Suporte'], [...$this->row($other), 'Status' => 'Em andamento'],
        ];

        $result = app(SprintReleaseService::class)->build($this->snapshot($rows), 17, '', '');

        $this->assertSame(2, $result['total']);
        $this->assertSame(['Melhoria', 'Suporte'], array_column($result['groups'], 'type'));
        $this->assertSame([1, 1], array_column($result['groups'], 'count'));
        $this->assertSame([18, 17], $result['sprints']);
        Http::assertNothingSent();
    }

    public function test_pending_local_summaries_do_not_consider_a_monday_summary_with_the_same_id(): void
    {
        Http::preventStrayRequests();
        $task = Task::factory()->create(['description' => null]);
        $author = User::factory()->create(['name' => 'Lia Silva']);
        TaskComment::factory()->for($task)->for($author)->create(['body' => 'Detalhes do ajuste discutido na revisão.']);
        ReleaseSummary::factory()->create(['item_id' => (string) $task->id, 'summary' => 'Resumo reservado de outro card.']);

        $pending = app(SprintReleaseService::class)->pendingSummaries($this->snapshot([$this->row($task)]), 17, '', '');

        $this->assertCount(1, $pending);
        $this->assertSame((string) $task->id, $pending[0]['id']);
        $this->assertNull($pending[0]['currentSummary']);
        $this->assertStringContainsString('Detalhes do ajuste discutido na revisão.', $pending[0]['text']);
        Http::assertNothingSent();
    }

    public function test_comment_loading_query_count_does_not_grow_with_the_number_of_local_tasks(): void
    {
        Http::preventStrayRequests();
        $author = User::factory()->create();
        $tasks = Task::factory()->count(4)->create(['description' => null]);
        foreach ($tasks as $task) {
            TaskComment::factory()->for($task)->for($author)->create(['body' => 'Detalhes do ajuste discutido na revisão.']);
        }
        $release = app(SprintReleaseService::class);
        $release->build($this->snapshot([$this->row($tasks->first())]), 17, '', '');
        DB::enableQueryLog();
        $release->build($this->snapshot([$this->row($tasks->first())]), 17, '', '');
        $singleCount = count(DB::getQueryLog());
        DB::flushQueryLog();

        $release->build($this->snapshot($tasks->map(fn (Task $task): array => $this->row($task))->all()), 17, '', '');

        $this->assertSame($singleCount, count(DB::getQueryLog()));
        Http::assertNothingSent();
    }

    /** @return array<string, mixed> */
    private function row(Task $task): array
    {
        return [
            'Id' => (string) $task->id, 'TaskId' => $task->id, 'Nome' => $task->name, 'Tipo' => 'Melhoria',
            'Status' => 'Implementado', 'Sprint' => 17, 'Descricao' => $task->description,
            'Responsavel' => '', 'Url' => '/tarefas?task='.$task->id,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function snapshot(array $rows): array
    {
        return ['source' => 'metrics', 'rows' => $rows, 'sprints' => [], 'syncedAt' => '2026-12-02T15:00:00+00:00'];
    }
}
