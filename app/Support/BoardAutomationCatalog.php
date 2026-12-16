<?php

namespace App\Support;

use App\Models\BoardAutomation;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\TaskBoard;

/**
 * Vocabulário das automações das tasks (valem para a lista inteira): gatilhos, operadores das condições, ações e os campos da task que elas leem
 * e alteram. Serve à validação (BoardAutomationRequest), ao motor (BoardAutomationEngine) e ao construtor da tela.
 */
class BoardAutomationCatalog
{
    /** Gatilhos, com o começo da frase mostrado no construtor ("Quando ..."). */
    public const TRIGGERS = [
        'task_created' => 'uma task for criada',
        'field_changed' => 'um campo mudar',
        'status_changed' => 'o status mudar para',
        'assignee_added' => 'uma pessoa for atribuída',
        'comment_created' => 'um comentário for criado',
        'date_arrives' => 'a data chegar',
        'checklist_completed' => 'o checklist for concluído',
    ];

    /** Gatilhos avaliados no próprio salvamento da task (TaskObserver); os demais vêm do histórico ou do agendador. */
    public const MODEL_TRIGGERS = ['task_created', 'field_changed', 'status_changed'];

    public const OPERATORS = [
        'equals' => 'for igual a',
        'not_equals' => 'for diferente de',
        'empty' => 'estiver vazio',
        'not_empty' => 'estiver preenchido',
        'contains' => 'contiver',
    ];

    /** Operadores que não usam valor. */
    public const UNARY_OPERATORS = ['empty', 'not_empty'];

    /** Ações. "Criar task derivada no quadro" (derive) saiu em 15/12/2026: no quadro único a task não é copiada. */
    public const ACTIONS = [
        'set_field' => 'definir campo',
        'clear_field' => 'limpar campo',
        'assign' => 'atribuir pessoa',
        'unassign' => 'remover pessoa',
        'add_current_sprint' => 'adicionar à sprint atual',
        'notify' => 'notificar pessoas',
        'comment' => 'comentar',
    ];

    /** Ações que só mexem nos campos da própria task (podem ir no mesmo salvamento). */
    public const FIELD_ACTIONS = ['set_field', 'clear_field'];

    /** Valor das ações e condições de data que significa "o dia de hoje" (São Paulo). */
    public const TODAY = '@today';

    /**
     * Campos da task que as automações leem e alteram, com o tipo do valor.
     *
     * @var array<string, array{label: string, type: 'option'|'text'|'number'|'bool'|'date'}>
     */
    public const FIELDS = [
        'status' => ['label' => 'Status', 'type' => 'option'],
        'type' => ['label' => 'Tipo', 'type' => 'option'],
        'priority' => ['label' => 'Prioridade', 'type' => 'option'],
        'planned' => ['label' => 'Planejada', 'type' => 'option'],
        'name' => ['label' => 'Nome', 'type' => 'text'],
        'module' => ['label' => 'Módulo', 'type' => 'text'],
        'client' => ['label' => 'Cliente', 'type' => 'text'],
        'impediment' => ['label' => 'Impedimento', 'type' => 'text'],
        'estimate_hours' => ['label' => 'Tempo estimado', 'type' => 'number'],
        'real_hours' => ['label' => 'Tempo real', 'type' => 'number'],
        'remaining_hours' => ['label' => 'Tempo restante revisado', 'type' => 'number'],
        'production_bug' => ['label' => 'Bug produção', 'type' => 'bool'],
        'rework' => ['label' => 'Retrabalho', 'type' => 'bool'],
        'new_feature' => ['label' => 'Nova funcionalidade', 'type' => 'bool'],
        'starts_on' => ['label' => 'Data início', 'type' => 'date'],
        'completed_on' => ['label' => 'Data de conclusão', 'type' => 'date'],
    ];

    /** Campos que não podem ficar vazios. */
    public const REQUIRED_FIELDS = ['name'];

    /**
     * @return list<string>
     */
    public static function fieldsOfType(string $type): array
    {
        return array_keys(array_filter(self::FIELDS, fn (array $field): bool => $field['type'] === $type));
    }

    /**
     * Onde a task nasce, para o gatilho "uma task for criada" (guardado na coluna `board` da regra). A demanda nova da
     * Nova Demanda e dos formulários nasce na etapa de demanda; a criada na própria lista, na de execução.
     *
     * @var array<string, string>
     */
    public const CREATION_STAGES = [
        'funil' => 'Nova Demanda / formulário',
        'tarefas' => 'Task criada na lista',
    ];

    /** Rótulo das regras antigas criadas para o backlog (nada mais cria task direto nessa etapa pela tela). */
    public const LEGACY_BACKLOG_STAGE = 'Item criado no backlog';

    /**
     * Etapa guardada na regra: a escolhida no gatilho "uma task for criada" e, nos demais gatilhos, a de execução (as
     * regras valem para todas as tasks).
     *
     * @param  array<string, mixed>|null  $trigger
     */
    public static function stageFor(?array $trigger, ?string $stage): TaskBoard
    {
        if (($trigger['type'] ?? null) !== 'task_created') {
            return TaskBoard::Tasks;
        }

        return TaskBoard::tryFrom((string) $stage) ?? TaskBoard::Tasks;
    }

    /**
     * Gatilho para a tela e o MCP: no "uma task for criada" vem junto a etapa em que a task nasce (`stage`).
     *
     * @return array<string, mixed>
     */
    public static function presentTrigger(BoardAutomation $automation): array
    {
        $trigger = (array) $automation->trigger;

        return ($trigger['type'] ?? null) === 'task_created' ? [...$trigger, 'stage' => $automation->board->value] : $trigger;
    }

    /**
     * O que o construtor da tela precisa para montar as frases: gatilhos, onde a task nasce, operadores, ações, campos
     * com as opções (um catálogo só para todas as tasks) e pessoas.
     *
     * @return array<string, mixed>
     */
    public static function builder(): array
    {
        $pairs = fn (array $map): array => array_map(fn (string $value, string $label): array => ['value' => $value, 'label' => $label], array_keys($map), $map);

        return [
            'triggers' => $pairs(self::TRIGGERS),
            'stages' => $pairs(self::CREATION_STAGES),
            'operators' => $pairs(self::OPERATORS),
            'actions' => $pairs(self::ACTIONS),
            'fields' => array_map(fn (string $field, array $info): array => [
                'value' => $field,
                'label' => $info['label'],
                'type' => $info['type'],
                'options' => $info['type'] === 'option' ? array_column(TaskFieldOption::labels($field, TaskBoard::Tasks), 'label') : [],
            ], array_keys(self::FIELDS), self::FIELDS),
            'users' => User::query()->orderBy('name')->get(['id', 'name'])->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])->all(),
        ];
    }
}
