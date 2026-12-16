<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SingleTaskPermissionsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_single_set_is_the_union_of_every_board_and_users_without_custom_permissions_keep_the_default(): void
    {
        $mixed = $this->userWithBoards(['funil' => ['view', 'create'], 'backlog' => ['delete'], 'tarefas' => ['view', 'comment', 'create']]);
        $empty = $this->userWithBoards(['funil' => [], 'backlog' => [], 'tarefas' => []]);
        $default = $this->userWithBoards(null);

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(['view', 'create', 'delete', 'comment'], $mixed->refresh()->task_permissions);
        $this->assertSame([], $empty->refresh()->task_permissions);
        $this->assertNull($default->refresh()->task_permissions);
    }

    public function test_down_keeps_the_boards_of_unchanged_users_and_spreads_later_changes_to_every_board(): void
    {
        $unchanged = $this->userWithBoards(['funil' => ['view', 'create'], 'backlog' => [], 'tarefas' => ['view']]);
        $changed = $this->userWithBoards(['funil' => ['view']]);
        $this->migration()->up();
        $changed->update(['task_permissions' => ['edit']]);

        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('users', 'task_permissions'));
        $this->assertSame(['funil' => ['view', 'create'], 'backlog' => [], 'tarefas' => ['view']], json_decode(DB::table('users')->where('id', $unchanged->id)->value('board_permissions'), true));
        $this->assertSame(array_fill_keys(['funil', 'backlog', 'tarefas'], ['view', 'edit']), json_decode(DB::table('users')->where('id', $changed->id)->value('board_permissions'), true));
    }

    /**
     * @param  array<string, list<string>>|null  $boards
     */
    private function userWithBoards(?array $boards): User
    {
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['board_permissions' => $boards === null ? null : json_encode($boards), 'task_permissions' => null]);

        return $user;
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_15_141000_add_task_permissions_to_users_table.php');
    }
}
