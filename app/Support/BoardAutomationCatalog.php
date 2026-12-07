<?php

namespace App\Support;

use App\Models\TaskFieldOption;
use App\Models\User;
use App\TaskBoard;

/**
 * Vocabulário das automações dos quadros: gatilhos, operadores das condições, ações e os campos da task que elas leem
 * e alteram. Serve à validação (BoardAutomationRequest), ao motor (BoardAutomationEngine) e ao construtor da tela.
 */
class BoardAutomationCatalog
{
    /** Gatilhos, com o começo da frase mostrado no construtor ("Quando ..."). */
    public const TRIGGERS = [
        'task_created' => 'uma task for criada',
        'field_changed' => 'um campo mudar',
        'status_changed' => 'o status mudar para',
        'moved_to_board' => 'uma task for movida para este quadro',
        'assignee_added' => 'uma pessoa for atribuída',
        'comment_created' => 'um comentário for criado',
        'date_arrives' => 'a data chegar',
        'checklist_completed' => 'o checklist for concluído',
    ];

    /** Gatilhos avaliados no próprio salvamento da task (TaskObserver); os demais vêm do histórico ou do agendador. */
    public const MODEL_TRIGGERS = ['task_created', 'field_changed', 'status_changed', 'moved_to_board'];

    public const OPERATORS = [
        'equals' => 'for igual a',
        'not_equals' => 'for diferente de',
        'empty' => 'estiver vazio',
        'not_empty' => 'estiver preenchido',
        'contains' => 'contiver',
    ];

    /** Operadores que não usam valor. */
    public const UNARY_OPERATORS = ['empty', 'not_empty'];

    public const ACTIONS = [
        'set_field' => 'definir campo',
        'clear_field' => 'limpar campo',
        'assign' => 'atribuir pessoa',
        'unassign' => 'remover pessoa',
        'move_board' => 'mover para o quadro',
        'derive' => 'criar task derivada no quadro',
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
     * O que o construtor da tela precisa para montar as frases do quadro: gatilhos, operadores, ações, campos com as
     * opções do quadro, quadros (com os status de cada um, para mover e derivar) e pessoas.
     *
     * @return array<string, mixed>
     */
    public static function forBoard(TaskBoard $board): array
    {
        $pairs = fn (array $map): array => array_map(fn (string $value, string $label): array => ['value' => $value, 'label' => $label], array_keys($map), $map);

        return [
            'triggers' => $pairs(self::TRIGGERS),
            'operators' => $pairs(self::OPERATORS),
            'actions' => $pairs(self::ACTIONS),
            'fields' => array_map(fn (string $field, array $info): array => [
                'value' => $field,
                'label' => $info['label'],
                'type' => $info['type'],
                'options' => $info['type'] === 'option' ? array_column(TaskFieldOption::labels($field, $board), 'label') : [],
            ], array_keys(self::FIELDS), self::FIELDS),
            'boards' => array_map(fn (TaskBoard $each): array => [
                'value' => $each->value,
                'label' => $each->label(),
                'statuses' => array_column(TaskFieldOption::labels('status', $each), 'label'),
            ], TaskBoard::cases()),
            'users' => User::query()->orderBy('name')->get(['id', 'name'])->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])->all(),
        ];
    }
}
