<?php

use App\Services\StatusSimplification;
use Illuminate\Database\Migrations\Migration;

/**
 * Simplificação para os 12 status oficiais (TaskStatuses): tasks (inclusive arquivadas e na lixeira), catálogo de
 * opções, automações, visões pessoais e rascunhos, com backup nas tabelas task_status_migration e
 * task_status_migration_configs. As regras ficam em StatusSimplification, a mesma classe que o comando
 * metrics:status-simulation usa para mostrar o resultado antes (só leitura). Roda antes da migration das 6 visões padrão
 * (2026_12_17_110000), que reescreve as visões compartilhadas. Pode rodar de novo sem efeito.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(StatusSimplification::class)->migrate();
    }

    /**
     * Volta os status (só das tasks que ninguém mudou depois), os vínculos de sprint, os eventos "migration" e as
     * configurações. As tabelas de backup ficam.
     */
    public function down(): void
    {
        app(StatusSimplification::class)->rollback();
    }
};
