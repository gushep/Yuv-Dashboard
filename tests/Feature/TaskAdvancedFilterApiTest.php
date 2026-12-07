<?php

namespace Tests\Feature;

use App\Models\Epic;
use App\Models\Sprint;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class TaskAdvancedFilterApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $filter
     * @param  array<string, mixed>  $extra
     */
    private function filtered(array $filter, array $extra = []): TestResponse
    {
        return $this->getJson('/api/tasks?'.http_build_query(['board' => 'tarefas', 'per_page' => 200, 'filter' => json_encode($filter), ...$extra]));
    }

    /**
     * @return list<int>
     */
    private function ids(TestResponse $response): array
    {
        $ids = $response->assertOk()->json('tasks.*.id');
        sort($ids);

        return $ids;
    }

    public function test_and_or_and_groups_combine_conditions_on_the_server(): void
    {
        $this->actingAs(User::factory()->create());
        $bugHigh = Task::factory()->create(['type' => 'Bug', 'priority' => 'Alta', 'status' => 'Fazendo']);
        $bugLow = Task::factory()->create(['type' => 'Bug', 'priority' => 'Baixa', 'status' => 'Fazendo']);
        $featureHigh = Task::factory()->create(['type' => 'Melhoria', 'priority' => 'Alta', 'status' => 'Backlog']);
        $done = Task::factory()->create(['type' => 'Melhoria', 'priority' => 'Baixa', 'status' => 'Concluído']);

        $and = ['conjunction' => 'and', 'rules' => [
            ['column' => 'type', 'operator' => 'is', 'value' => ['Bug']],
            ['column' => 'priority', 'operator' => 'is', 'value' => ['Alta']],
        ]];
        $or = ['conjunction' => 'or', 'rules' => $and['rules']];
        $grouped = ['conjunction' => 'or', 'rules' => [
            ['conjunction' => 'and', 'rules' => [
                ['column' => 'type', 'operator' => 'is', 'value' => ['Bug']],
                ['column' => 'priority', 'operator' => 'is_not', 'value' => ['Alta']],
            ]],
            ['column' => 'status', 'operator' => 'is', 'value' => ['Concluído']],
        ]];

        $this->assertSame([$bugHigh->id], $this->ids($this->filtered($and)));
        $this->assertSame([$bugHigh->id, $bugLow->id, $featureHigh->id], $this->ids($this->filtered($or)));
        $this->assertSame([$bugLow->id, $done->id], $this->ids($this->filtered($grouped)));
    }

    public function test_text_number_date_and_checkbox_operators(): void
    {
        $this->actingAs(User::factory()->create());
        $checkout = Task::factory()->create(['name' => 'Ajustar checkout', 'client' => 'Loja A', 'estimate_hours' => 8, 'starts_on' => '2026-11-10', 'production_bug' => true]);
        $login = Task::factory()->create(['name' => 'Tela de login', 'client' => null, 'estimate_hours' => 2, 'starts_on' => '2026-12-01', 'production_bug' => false]);
        $empty = Task::factory()->create(['name' => 'Sem estimativa', 'client' => '', 'estimate_hours' => null, 'starts_on' => null]);

        $rule = fn (string $column, string $operator, mixed $value = null): array => ['rules' => [['column' => $column, 'operator' => $operator, 'value' => $value]]];

        $this->assertSame([$checkout->id], $this->ids($this->filtered($rule('name', 'contains', 'checkout'))));
        $this->assertSame([$login->id, $empty->id], $this->ids($this->filtered($rule('name', 'not_contains', 'checkout'))));
        $this->assertSame([$login->id, $empty->id], $this->ids($this->filtered($rule('client', 'empty'))));
        $this->assertSame([$checkout->id], $this->ids($this->filtered($rule('client', 'not_empty'))));
        $this->assertSame([$checkout->id], $this->ids($this->filtered($rule('estimateHours', 'gt', 4))));
        $this->assertSame([$login->id], $this->ids($this->filtered($rule('estimateHours', 'lte', 4))));
        $this->assertSame([$empty->id], $this->ids($this->filtered($rule('estimateHours', 'empty'))));
        $this->assertSame([$checkout->id], $this->ids($this->filtered($rule('startsOn', 'before', '2026-11-30'))));
        $this->assertSame([$login->id], $this->ids($this->filtered($rule('startsOn', 'after', '2026-11-30'))));
        $this->assertSame([$checkout->id], $this->ids($this->filtered($rule('productionBug', 'checked'))));
        $this->assertSame([$login->id, $empty->id], $this->ids($this->filtered($rule('productionBug', 'unchecked'))));
    }

    public function test_people_sprint_and_epic_filters_including_me_and_the_current_sprint(): void
    {
        $this->actingAs($me = User::factory()->create());
        $ana = User::factory()->create();
        $current = Sprint::factory()->create(['starts_on' => now()->subDays(2)->toDateString(), 'ends_on' => now()->addDays(5)->toDateString()]);
        $old = Sprint::factory()->create(['starts_on' => now()->subDays(30)->toDateString(), 'ends_on' => now()->subDays(20)->toDateString(), 'completed_at' => now()->subDays(19)]);
        $epic = Epic::factory()->create();
        $mine = Task::factory()->create(['epic_id' => $epic->id]);
        $mine->syncAssignees([$me->id]);
        $mine->syncSprints([$current->id]);
        $anas = Task::factory()->create();
        $anas->syncAssignees([$ana->id]);
        $anas->syncSprints([$old->id]);
        $nobody = Task::factory()->create();

        $rule = fn (string $column, string $operator, mixed $value = null): array => ['rules' => [['column' => $column, 'operator' => $operator, 'value' => $value]]];

        $this->assertSame([$mine->id], $this->ids($this->filtered($rule('assignees', 'is', ['me']))));
        $this->assertSame([$anas->id, $nobody->id], $this->ids($this->filtered($rule('assignees', 'is_not', [$me->id]))));
        $this->assertSame([$nobody->id], $this->ids($this->filtered($rule('assignees', 'empty'))));
        $this->assertSame([$mine->id], $this->ids($this->filtered($rule('sprints', 'is', ['current']))));
        $this->assertSame([$anas->id], $this->ids($this->filtered($rule('sprints', 'is', [$old->id]))));
        $this->assertSame([$mine->id], $this->ids($this->filtered($rule('epic', 'is', [$epic->id]))));
        $this->assertSame([$anas->id], $this->ids($this->getJson('/api/tasks?board=tarefas&people[]='.$ana->id)));
    }

    public function test_invalid_filters_are_rejected_with_a_clear_message(): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson('/api/tasks?filter=nao-e-json')->assertUnprocessable()->assertJsonValidationErrors(['filter' => 'Filtro em formato inválido.']);
        $this->filtered(['rules' => [['column' => 'senha', 'operator' => 'is', 'value' => 'x']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['filter' => 'Coluna desconhecida no filtro: senha.']);
        $this->filtered(['rules' => [['column' => 'estimateHours', 'operator' => 'contains', 'value' => '2']]])
            ->assertUnprocessable()->assertJsonValidationErrors('filter');
        $this->filtered(['rules' => [['column' => 'startsOn', 'operator' => 'before', 'value' => '31/12/2026']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['filter' => 'O filtro de startsOn precisa de uma data (AAAA-MM-DD).']);
        $this->filtered(['rules' => [['rules' => [['rules' => []]]]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['filter' => 'Grupos de filtros não podem ficar dentro de outro grupo.']);
        $this->filtered(['conjunction' => 'xor', 'rules' => []])->assertUnprocessable()->assertJsonValidationErrors('filter');
    }

    public function test_group_counts_cover_the_whole_filtered_result_not_only_the_page(): void
    {
        $this->actingAs(User::factory()->create());
        $ana = User::factory()->create();
        $sprint = Sprint::factory()->create();
        Task::factory()->count(3)->create(['status' => 'Fazendo']);
        $done = Task::factory()->create(['status' => 'Concluído']);
        $done->syncAssignees([$ana->id]);
        $done->syncSprints([$sprint->id]);
        Task::factory()->create(['status' => null]);
        Task::factory()->create(['status' => 'Fazendo', 'type' => 'Bug']);

        $filter = ['rules' => [['column' => 'type', 'operator' => 'is_not', 'value' => ['Bug']]]];
        $byStatus = $this->getJson('/api/tasks?'.http_build_query(['board' => 'tarefas', 'per_page' => 1, 'group_by' => 'status', 'filter' => json_encode($filter)]))->assertOk();
        $this->assertCount(1, $byStatus->json('tasks'));
        $this->assertEqualsCanonicalizing([['key' => 'Fazendo', 'count' => 3], ['key' => 'Concluído', 'count' => 1], ['key' => null, 'count' => 1]], $byStatus->json('groups'));

        $this->assertEqualsCanonicalizing(
            [['key' => $ana->id, 'count' => 1], ['key' => null, 'count' => 5]],
            $this->getJson('/api/tasks?board=tarefas&group_by=assignees')->assertOk()->json('groups'),
        );
        $this->assertEqualsCanonicalizing(
            [['key' => $sprint->id, 'count' => 1], ['key' => null, 'count' => 5]],
            $this->getJson('/api/tasks?board=tarefas&group_by=sprints')->assertOk()->json('groups'),
        );
        $this->getJson('/api/tasks?group_by=senha')->assertUnprocessable()->assertJsonValidationErrors('group_by');
    }
}
