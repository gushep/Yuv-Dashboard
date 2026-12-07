<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * As antigas abas da tela Tarefas viram visualizações compartilhadas dos quadros, criadas pelo sistema (sem dono).
     * Roda de novo sem duplicar: só cria a visualização que ainda não existe com o mesmo nome no quadro.
     *
     * @var list<array{board: string, name: string, config: array<string, mixed>}>
     */
    private const VIEWS = [
        ['board' => 'tarefas', 'name' => 'Visão 360°', 'config' => []],
        ['board' => 'tarefas', 'name' => 'Sprint atual', 'config' => [
            'filter' => ['conjunction' => 'and', 'rules' => [['column' => 'sprints', 'operator' => 'is', 'value' => ['current']]]],
            'groupBy' => 'status',
        ]],
        ['board' => 'tarefas', 'name' => 'Suporte', 'config' => [
            'filter' => ['conjunction' => 'and', 'rules' => [['column' => 'type', 'operator' => 'is', 'value' => ['Suporte']]]],
            'groupBy' => 'sprints',
        ]],
        ['board' => 'tarefas', 'name' => 'Épicos', 'config' => [
            'filter' => ['conjunction' => 'and', 'rules' => [['column' => 'epic', 'operator' => 'not_empty']]],
            'groupBy' => 'epic',
        ]],
        ['board' => 'funil', 'name' => 'Roadmap', 'config' => []],
        ['board' => 'backlog', 'name' => 'Backlog', 'config' => []],
    ];

    public function up(): void
    {
        Schema::table('task_saved_views', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->change();
        });

        $now = now();
        foreach (self::VIEWS as $position => $view) {
            $exists = DB::table('task_saved_views')->where('board', $view['board'])->where('shared', true)->where('name', $view['name'])->exists();
            if ($exists) {
                continue;
            }
            DB::table('task_saved_views')->insert([
                'user_id' => null, 'name' => $view['name'], 'board' => $view['board'], 'shared' => true, 'position' => $position,
                'filters' => json_encode([]), 'config' => $view['config'] === [] ? null : json_encode($view['config']),
                'mode' => 'list', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /**
     * Tira só as visualizações do sistema; as criadas pelas pessoas ficam.
     */
    public function down(): void
    {
        DB::table('task_saved_views')->whereNull('user_id')->delete();
    }
};
