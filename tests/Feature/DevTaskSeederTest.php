<?php

namespace Tests\Feature;

use App\Models\Sprint;
use App\Models\Task;
use App\Models\User;
use Database\Seeders\DevTaskSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DevTaskSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_cards_in_several_statuses_for_another_user_without_duplicating(): void
    {
        $this->seed(DevTaskSeeder::class);
        $this->seed(DevTaskSeeder::class);

        $assignee = User::sole();
        $this->assertNotSame('dev@teste.com.br', $assignee->email);
        $this->assertSame(12, Task::count());
        $this->assertEqualsCanonicalizing(
            ['A fazer', 'Em andamento', 'Em QA', 'Bloqueado', 'Concluído', 'Cancelado'],
            Task::query()->distinct()->pluck('status')->all(),
        );
        $sprint = Sprint::current();
        $this->assertSame(12, $sprint->tasks()->count());
        foreach (Task::all() as $task) {
            $this->assertSame([$assignee->id], $task->assignees()->pluck('users.id')->all());
        }
    }

    public function test_it_creates_nothing_in_production(): void
    {
        $this->app['env'] = 'production';

        (new DevTaskSeeder)->run();

        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseCount('users', 0);
    }
}
