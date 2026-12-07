<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use App\Screen;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Colunas personalizadas (board_columns / task_custom_values) no mover entre quadros. As tabelas vêm da frente de
 * colunas dos quadros; enquanto ela não estiver integrada, o teste cria o mínimo delas.
 */
class TaskBoardMoveCustomColumnsTest extends TestCase
{
    use RefreshDatabase;

    private int $phase;

    private int $backlogPhase;

    private int $document;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::hasTable('board_columns')) {
            Schema::create('board_columns', function (Blueprint $table) {
                $table->id();
                $table->string('board', 20);
                $table->string('key', 100);
                $table->string('label', 120);
                $table->string('type', 20);
                $table->json('settings')->nullable();
                $table->unsignedInteger('position')->default(0);
                $table->timestamp('archived_at')->nullable();
                $table->boolean('is_system')->default(false);
                $table->timestamps();
            });
            Schema::create('task_custom_values', function (Blueprint $table) {
                $table->id();
                $table->foreignId('task_id');
                $table->foreignId('board_column_id');
                $table->json('value');
                $table->text('value_text')->nullable();
                $table->decimal('value_number', 20, 4)->nullable();
                $table->timestamps();
            });
        }
        $this->phase = $this->column('tarefas', 'fase', 'Fase', 'status', ['A Fazer', 'Em Revisão']);
        $this->backlogPhase = $this->column('backlog', 'fase_backlog', 'FASE', 'status', ['Em revisão', 'Pronto']);
        $this->document = $this->column('tarefas', 'documento', 'Documento', 'link');
    }

    public function test_preview_compares_custom_option_columns_and_warns_about_columns_missing_in_destination(): void
    {
        $review = Task::factory()->create();
        $todo = Task::factory()->create();
        $this->value($review, $this->phase, 'Em Revisão');
        $this->value($todo, $this->phase, 'A Fazer');
        $this->value($todo, $this->document, 'https://exemplo.test/doc');
        $this->actingAs($this->mover());

        $response = $this->getJson('/api/tasks/move-preview?'.http_build_query(['ids' => [$review->id, $todo->id], 'to' => 'backlog']))->assertOk();

        $custom = collect($response->json('fields'))->firstWhere('field', 'custom:fase');
        $this->assertSame('Fase', $custom['label']);
        $this->assertSame(['equivalent', 'Em revisão'], [$custom['values'][0]['match'], $custom['values'][0]['target']]);
        $this->assertSame('missing', $custom['values'][1]['match']);
        $warning = collect($response->json('boardOnly'))->firstWhere('field', 'custom:documento');
        $this->assertSame(1, $warning['count']);
    }

    public function test_bulk_move_carries_custom_values_to_the_matching_column_with_the_mapping(): void
    {
        $review = Task::factory()->create();
        $todo = Task::factory()->create();
        $this->value($review, $this->phase, 'Em Revisão');
        $this->value($todo, $this->phase, 'A Fazer');
        $this->value($todo, $this->document, 'https://exemplo.test/doc');
        $user = $this->mover();
        $this->actingAs($user);

        $this->postJson('/api/tasks/move-bulk', [
            'ids' => [$review->id, $todo->id], 'to' => 'backlog', 'mapping' => ['custom:fase' => ['A Fazer' => 'Pronto']],
        ])->assertOk()->assertJsonPath('summary.moved', 2);

        $this->assertSame('Em revisão', json_decode((string) DB::table('task_custom_values')->where('task_id', $review->id)->where('board_column_id', $this->backlogPhase)->value('value')));
        $this->assertSame('Pronto', DB::table('task_custom_values')->where('task_id', $todo->id)->where('board_column_id', $this->backlogPhase)->value('value_text'));
        $this->assertTrue(DB::table('task_custom_values')->where('task_id', $todo->id)->where('board_column_id', $this->document)->exists());
        $this->assertTrue($todo->events()->where('field', 'custom:fase_backlog')->where('user_id', $user->id)->exists());
    }

    public function test_bulk_move_rejects_a_custom_target_outside_the_destination_column_options(): void
    {
        $task = Task::factory()->create();
        $this->value($task, $this->phase, 'A Fazer');
        $this->actingAs($this->mover());

        $this->postJson('/api/tasks/move-bulk', ['ids' => [$task->id], 'to' => 'backlog', 'mapping' => ['custom:fase' => ['A Fazer' => 'Inventado']]])
            ->assertUnprocessable()->assertJsonValidationErrors(['mapping.custom:fase']);
    }

    /**
     * @param  list<string>  $options
     */
    private function column(string $board, string $key, string $label, string $type, array $options = []): int
    {
        return DB::table('board_columns')->insertGetId([
            'board' => $board, 'key' => $key, 'label' => $label, 'type' => $type, 'is_system' => false,
            'settings' => json_encode(['options' => array_map(fn (string $option): array => ['label' => $option, 'color' => null], $options)]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function value(Task $task, int $column, string $value): void
    {
        DB::table('task_custom_values')->insert(['task_id' => $task->id, 'board_column_id' => $column, 'value' => json_encode($value), 'value_text' => $value, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function mover(): User
    {
        return User::factory()->withScreens(Screen::RawData)->withBoardPermissions(['tarefas' => ['move'], 'backlog' => ['create']])->create();
    }
}
