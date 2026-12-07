<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskIndicatorFieldsTest extends TestCase
{
    use RefreshDatabase;

    public function test_task_keeps_revised_remaining_hours_impediment_and_module(): void
    {
        $task = Task::factory()->create([
            'estimate_hours' => 8,
            'real_hours' => 6,
            'remaining_hours' => 5.25,
            'impediment' => 'Aguardando acesso do cliente',
            'module' => 'Rastreamento',
        ]);

        $persisted = $task->fresh();

        $this->assertSame('5.25', $persisted->remaining_hours);
        $this->assertSame('Aguardando acesso do cliente', $persisted->impediment);
        $this->assertSame('Rastreamento', $persisted->module);
    }

    public function test_changed_indicator_fields_record_previous_and_new_values_with_the_actor(): void
    {
        $task = Task::factory()->create([
            'remaining_hours' => 5.25,
            'impediment' => 'Aguardando acesso',
            'module' => 'Rastreamento',
        ]);
        $this->actingAs($actor = User::factory()->create());

        $task->update(['remaining_hours' => 0, 'impediment' => 'Resolvido', 'module' => 'Relatórios']);

        $events = $task->events()->where('field', '!=', 'created')->get()->keyBy('field');
        $this->assertSame(['impediment', 'module', 'remaining_hours'], $events->keys()->sort()->values()->all());
        $this->assertSame([5.25, 0], [$events['remaining_hours']->from_value, $events['remaining_hours']->to_value]);
        $this->assertSame(['Aguardando acesso', 'Resolvido'], [$events['impediment']->from_value, $events['impediment']->to_value]);
        $this->assertSame(['Rastreamento', 'Relatórios'], [$events['module']->from_value, $events['module']->to_value]);
        $this->assertSame([$actor->id], $events->pluck('user_id')->unique()->values()->all());
        $this->assertSame('0.00', $task->fresh()->remaining_hours);
    }

    public function test_clearing_indicator_fields_preserves_null_and_records_the_clear(): void
    {
        $task = Task::factory()->create([
            'remaining_hours' => 0,
            'impediment' => 'Bloqueado',
            'module' => 'Rastreamento',
        ]);

        $task->update(['remaining_hours' => null, 'impediment' => null, 'module' => null]);

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'remaining_hours' => null, 'impediment' => null, 'module' => null]);
        $events = $task->events()->where('field', '!=', 'created')->get()->keyBy('field');
        $this->assertSame([0, null], [$events['remaining_hours']->from_value, $events['remaining_hours']->to_value]);
        $this->assertSame(['Bloqueado', null], [$events['impediment']->from_value, $events['impediment']->to_value]);
        $this->assertSame(['Rastreamento', null], [$events['module']->from_value, $events['module']->to_value]);
    }

    public function test_saving_unchanged_indicator_fields_does_not_duplicate_history(): void
    {
        $task = Task::factory()->create(['remaining_hours' => 5.25, 'impediment' => null, 'module' => 'Rastreamento']);

        $task->update(['remaining_hours' => '5.25', 'impediment' => null, 'module' => 'Rastreamento']);

        $this->assertSame(0, $task->events()->whereIn('field', ['remaining_hours', 'impediment', 'module'])->count());
    }

    public function test_indicator_fields_are_optional_for_existing_task_creation_flows(): void
    {
        $task = Task::factory()->create();

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'remaining_hours' => null, 'impediment' => null, 'module' => null]);
    }
}
