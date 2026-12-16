<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Contrato de UI da tela Tarefas (AGENTS.md): ordem padrão e colunas ocultas da visão padrão "Sprint atual", gravadas
 * pela migration 2026_12_16_120000, sem mudar filtro, agrupamento nem os rascunhos pessoais.
 */
class SprintAtualDefaultColumnsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const FILTER = ['conjunction' => 'and', 'rules' => [['column' => 'sprints', 'operator' => 'is', 'value' => ['current']]]];

    private function column(string $key, string $label, bool $system = false, int $position = 500, bool $archived = false): void
    {
        DB::table('board_columns')->updateOrInsert(['board' => 'tarefas', 'key' => $key], [
            'label' => $label, 'type' => 'text', 'position' => $position, 'hidden' => false, 'is_system' => $system,
            'archived_at' => $archived ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_16_120000_set_sprint_atual_default_columns.php');
    }

    /**
     * Visão padrão "Sprint atual" no estado de antes: filtro e agrupamento do seed e uma coluna listada oculta.
     *
     * @return array<string, mixed>
     */
    private function resetView(): array
    {
        $config = ['filter' => self::FILTER, 'groupBy' => 'status', 'sort' => ['key' => 'position', 'direction' => 'asc'],
            'hiddenColumns' => ['client', 'custom:origem'], 'showEmptyGroups' => true];
        DB::table('task_saved_views')->where('shared', true)->where('name', 'Sprint atual')->update(['config' => json_encode($config)]);

        return $config;
    }

    /** @return array<string, mixed> */
    private function viewConfig(): array
    {
        return json_decode(DB::table('task_saved_views')->where('shared', true)->where('name', 'Sprint atual')->value('config'), true);
    }

    public function test_sprint_atual_gets_the_contract_order_and_hidden_columns_keeping_filter_and_grouping(): void
    {
        foreach (['id' => 'Código', 'name' => 'Nome', 'assignees' => 'Responsáveis', 'status' => 'Status', 'type' => 'Tipo', 'priority' => 'Prioridade', 'client' => 'Cliente'] as $key => $label) {
            $this->column($key, $label, system: true, position: 10);
        }
        $this->column('mockup', 'Mockup');
        $this->column('solicitante', 'Solicitante');
        $this->column('nome_solicitante', 'Nome solicitante', archived: true);
        $this->column('origem', 'Origem');
        $this->column('data_do_registro', 'Data do registro');
        $this->column('solucao_proposta', 'Solução proposta');
        $this->column('quem_e_afetado_2', 'Quem é afetado?');
        $this->column('motivacao', 'Motivação para demanda do negócio');
        $this->column('mrr', 'MRR');
        $this->column('submission_link', 'Submission link');
        $this->column('form_view', 'Form view');
        $this->column('espelho', 'Espelho');
        $this->column('outra', 'Outra coluna');
        $before = $this->resetView();
        $user = User::factory()->create();
        $viewId = DB::table('task_saved_views')->where('shared', true)->where('name', 'Sprint atual')->value('id');
        $draftConfig = json_encode(['columnOrder' => ['name', 'status'], 'hiddenColumns' => []]);
        DB::table('task_view_drafts')->insert(['user_id' => $user->id, 'task_saved_view_id' => $viewId, 'mode' => 'list', 'config' => $draftConfig, 'created_at' => now(), 'updated_at' => now()]);

        $this->migration()->up();
        $this->migration()->up();

        $config = $this->viewConfig();
        $this->assertSame([
            'id', 'name', 'status', 'priority', 'type', 'planned', 'estimateHours', 'realHours', 'custom:mockup', 'rework', 'productionBug',
            'custom:solicitante', 'custom:origem', 'custom:data_do_registro', 'custom:solucao_proposta', 'custom:quem_e_afetado_2',
            'custom:motivacao', 'custom:mrr',
        ], array_slice($config['columnOrder'], 0, 18));
        $this->assertSame(['assignees', 'client', 'custom:submission_link', 'custom:form_view', 'custom:espelho', 'custom:outra'], array_slice($config['columnOrder'], 18));
        $this->assertEqualsCanonicalizing(['client', 'assignees', 'custom:submission_link', 'custom:form_view', 'custom:espelho'], $config['hiddenColumns'], 'Origem volta a aparecer; Pessoas cai na coluna dos responsáveis.');
        $this->assertSame([$before['filter'], $before['groupBy'], $before['sort'], true], [$config['filter'], $config['groupBy'], $config['sort'], $config['showEmptyGroups']]);
        $this->assertSame($draftConfig, DB::table('task_view_drafts')->where('task_saved_view_id', $viewId)->value('config'), 'Rascunho pessoal não muda.');

        $this->migration()->down();

        $restored = $this->viewConfig();
        $this->assertArrayNotHasKey('columnOrder', $restored);
        $this->assertSame(['client'], $restored['hiddenColumns']);
        $this->assertSame([$before['filter'], $before['groupBy']], [$restored['filter'], $restored['groupBy']]);
    }

    public function test_missing_custom_columns_are_skipped_and_a_column_named_pessoas_is_hidden_instead_of_the_assignees(): void
    {
        $this->column('pessoas', 'Pessoas');
        $this->column('possivel_mrr', 'Possível MRR');
        $this->resetView();

        $this->migration()->up();

        $config = $this->viewConfig();
        $this->assertSame([
            'id', 'name', 'status', 'priority', 'type', 'planned', 'estimateHours', 'realHours', 'rework', 'productionBug', 'custom:possivel_mrr', 'custom:pessoas',
        ], $config['columnOrder']);
        $this->assertEqualsCanonicalizing(['client', 'custom:origem', 'custom:pessoas'], $config['hiddenColumns']);
        $this->assertSame(self::FILTER, $config['filter']);
    }
}
