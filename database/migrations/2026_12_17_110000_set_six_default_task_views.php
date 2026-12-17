<?php

use App\Support\TaskStatuses;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seis visões padrão da tela Tarefas (simplificação para 12 status, 16/12/2026), nesta ordem: Visão 360°, Triagem,
 * Roadmap, Backlog, Sprint atual e Suporte. Cada uma recebe o filtro de status do escopo e o filtro de arquivadas
 * "active" (só as não arquivadas); colunas, larguras, agrupamento, ordenação e modo das que já existem ficam como estão
 * (contrato de UI da Sprint atual, itens 10 a 12 do AGENTS.md). A visão é achada pelo nome entre as padrão (shared),
 * com ou sem dono; a que falta é criada. Se não houver "Sprint atual" mas houver uma padrão chamada "Sprint", ela vira a
 * "Sprint atual" (mesmas colunas). As demais visões padrão (Épicos, Bug prod., Melhorias, Retrabalho e qualquer outra)
 * são apagadas, por decisão do PO; as pessoais não mudam.
 *
 * Antes de mudar, guarda todas as visões padrão como estavam em `task_saved_view_backups`, para o down() devolver.
 * Roda numa transação e pode rodar de novo sem efeito.
 */
return new class extends Migration
{
    private const BACKUP = 'task_saved_view_backups';

    private const USER_BACKUP = 'task_saved_view_user_backups';

    /** Nome antigo aceito no lugar da "Sprint atual" quando ela não existe. */
    private const SPRINT_ALIAS = 'Sprint';

    public function up(): void
    {
        if (! Schema::hasTable(self::BACKUP)) {
            Schema::create(self::BACKUP, function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('view_id');
                $table->json('row');
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable(self::USER_BACKUP)) {
            Schema::create(self::USER_BACKUP, function (Blueprint $table) {
                $table->id();
                $table->string('kind', 20);
                $table->json('row');
            });
        }

        DB::transaction(function (): void {
            $this->backup();
            $now = now();
            $keep = [];
            foreach ($this->views() as $position => $view) {
                $row = $this->find($view['name']);
                if ($row === null && $view['name'] === 'Sprint atual') {
                    $row = $this->find(self::SPRINT_ALIAS);
                }
                if ($row === null) {
                    $keep[] = DB::table('task_saved_views')->insertGetId([
                        'user_id' => null, 'name' => $view['name'], 'board' => null, 'shared' => true, 'position' => $position,
                        'filters' => json_encode([]), 'config' => json_encode([...$view['new'], ...$view['config']], JSON_UNESCAPED_UNICODE),
                        'mode' => 'list', 'created_at' => $now, 'updated_at' => $now,
                    ]);

                    continue;
                }
                $config = [...(json_decode((string) $row->config, true) ?: []), ...$view['config']];
                DB::table('task_saved_views')->where('id', $row->id)->update([
                    'name' => $view['name'], 'board' => null, 'position' => $position,
                    'config' => json_encode($config, JSON_UNESCAPED_UNICODE), 'updated_at' => $now,
                ]);
                $keep[] = $row->id;
            }
            DB::table('task_saved_views')->where('shared', true)->whereNotIn('id', $keep)->delete();
        });
    }

    /**
     * Devolve as visões padrão como estavam antes do up(): apaga as padrão criadas por ele e regrava as guardadas (as
     * apagadas voltam com o mesmo id). Restaura rascunhos e referências removidas, preservando escolhas posteriores
     * detectáveis da pessoa e ignorando contas que já não existem.
     */
    public function down(): void
    {
        if (! Schema::hasTable(self::BACKUP)) {
            return;
        }
        DB::transaction(function (): void {
            $rows = DB::table(self::BACKUP)->orderBy('id')->get();
            DB::table('task_saved_views')->where('shared', true)->whereNotIn('id', $rows->pluck('view_id'))->delete();
            foreach ($rows as $backup) {
                $row = json_decode((string) $backup->row, true);
                DB::table('task_saved_views')->updateOrInsert(['id' => $row['id']], $row);
            }
            $this->restoreUserState();
        });
        Schema::dropIfExists(self::USER_BACKUP);
        Schema::drop(self::BACKUP);
    }

    /**
     * As seis visões, na ordem das abas: o que muda na configuração e, para a que for criada, o agrupamento.
     *
     * @return list<array{name: string, config: array<string, mixed>, new: array<string, mixed>}>
     */
    private function views(): array
    {
        $status = fn (array $statuses): array => ['column' => 'status', 'operator' => 'is', 'value' => $statuses];
        $current = ['column' => 'sprints', 'operator' => 'is', 'value' => ['current']];
        $view = fn (string $name, array $rules, ?string $groupBy): array => [
            'name' => $name,
            'config' => ['filter' => ['conjunction' => 'and', 'rules' => $rules], 'archived' => 'active'],
            'new' => ['groupBy' => $groupBy],
        ];

        return [
            $view('Visão 360°', [], null),
            $view('Triagem', [$status(TaskStatuses::TRIAGE)], 'status'),
            $view('Roadmap', [$status(TaskStatuses::PRODUCT_ROADMAP)], 'status'),
            $view('Backlog', [$status([TaskStatuses::BACKLOG])], 'status'),
            $view('Sprint atual', [$current, $status(TaskStatuses::SPRINT), ['column' => 'type', 'operator' => 'is_not', 'value' => ['Suporte']]], 'status'),
            $view('Suporte', [['column' => 'type', 'operator' => 'is', 'value' => ['Suporte']], $current, $status(TaskStatuses::SPRINT)], 'sprints'),
        ];
    }

    /** A visão padrão com esse nome (a mais antiga, se houver repetida; as outras saem como extras). */
    private function find(string $name): ?object
    {
        return DB::table('task_saved_views')->where('shared', true)->where('name', $name)->orderBy('id')->first();
    }

    /** Guarda as visões padrão como estão, só na primeira vez (rodar de novo não troca o retrato de antes). */
    private function backup(): void
    {
        if (DB::table(self::BACKUP)->exists()) {
            return;
        }
        $now = now();
        $viewIds = DB::table('task_saved_views')->where('shared', true)->pluck('id');
        foreach (DB::table('task_view_preferences')->whereIn('default_view_id', $viewIds)->orWhereIn('last_view_id', $viewIds)->get() as $row) {
            DB::table(self::USER_BACKUP)->insert(['kind' => 'preferences', 'row' => json_encode((array) $row, JSON_UNESCAPED_UNICODE)]);
        }
        foreach (DB::table('task_view_drafts')->whereIn('task_saved_view_id', $viewIds)->get() as $row) {
            DB::table(self::USER_BACKUP)->insert(['kind' => 'draft', 'row' => json_encode((array) $row, JSON_UNESCAPED_UNICODE)]);
        }
        foreach (DB::table('task_saved_views')->where('shared', true)->orderBy('id')->get() as $row) {
            DB::table(self::BACKUP)->insert(['view_id' => $row->id, 'row' => json_encode((array) $row, JSON_UNESCAPED_UNICODE), 'created_at' => $now]);
        }
    }

    /** Devolve somente o estado removido pela exclusão das visões; alterações posteriores continuam valendo. */
    private function restoreUserState(): void
    {
        if (! Schema::hasTable(self::USER_BACKUP)) {
            return;
        }
        foreach (DB::table(self::USER_BACKUP)->orderBy('id')->get() as $backup) {
            $row = json_decode((string) $backup->row, true);
            if (! DB::table('users')->where('id', $row['user_id'])->exists()) {
                continue;
            }
            if ($backup->kind === 'draft') {
                if (DB::table('task_saved_views')->where('id', $row['task_saved_view_id'])->exists()) {
                    DB::table('task_view_drafts')->insertOrIgnore($row);
                }

                continue;
            }
            foreach (['default_view_id', 'last_view_id'] as $column) {
                if ($row[$column] !== null && DB::table('task_saved_views')->where('id', $row[$column])->exists()) {
                    DB::table('task_view_preferences')->where('user_id', $row['user_id'])->where('updated_at', $row['updated_at'])->whereNull($column)->update([$column => $row[$column]]);
                }
            }
        }
    }
};
