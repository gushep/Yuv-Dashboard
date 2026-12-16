<?php

namespace Tests\Feature;

use App\Models\BoardColumn;
use App\Services\BoardColumns;
use App\TaskBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BoardColumnsDefaultOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_order_starts_with_table_main_columns(): void
    {
        $expected = [
            'id', 'name', 'assignees', 'status', 'type', 'priority', 'planned', 'estimateHours', 'realHours',
            'rework', 'productionBug', 'client',
        ];

        $this->assertSame($expected, array_slice(BoardColumns::SYSTEM_ORDER, 0, count($expected)));
        $this->assertSame(array_keys(BoardColumns::SYSTEM), BoardColumns::SYSTEM_ORDER);
    }

    public function test_ensure_system_creates_columns_in_default_order(): void
    {
        app(BoardColumns::class)->ensureSystem(TaskBoard::Tasks);

        $positions = BoardColumn::query()
            ->where('board', TaskBoard::Tasks->value)
            ->where('is_system', true)
            ->orderBy('position')
            ->pluck('key')
            ->all();

        $this->assertSame(BoardColumns::SYSTEM_ORDER, $positions);
    }

    public function test_migration_reorders_existing_system_columns(): void
    {
        app(BoardColumns::class)->ensureSystem(TaskBoard::Tasks);
        BoardColumn::query()->where('board', TaskBoard::Tasks->value)->where('key', 'client')->update(['position' => 5]);
        BoardColumn::query()->where('board', TaskBoard::Tasks->value)->where('key', 'id')->update(['position' => 500]);

        $custom = BoardColumn::factory()->create([
            'board' => TaskBoard::Tasks,
            'key' => 'campo_extra',
            'label' => 'Campo extra',
            'position' => 15,
            'is_system' => false,
        ]);

        $migration = require database_path('migrations/2026_12_13_015500_reorder_tasks_board_columns_default.php');
        $migration->up();

        $this->assertSame(10, (int) BoardColumn::query()->where('board', TaskBoard::Tasks->value)->where('key', 'id')->value('position'));
        $this->assertSame(120, (int) BoardColumn::query()->where('board', TaskBoard::Tasks->value)->where('key', 'client')->value('position'));
        $this->assertSame('campo_extra', BoardColumn::query()->find($custom->id)?->key);
        $this->assertSame((count(BoardColumns::SYSTEM_ORDER) + 2) * 10, (int) BoardColumn::query()->find($custom->id)?->position);
    }
}
