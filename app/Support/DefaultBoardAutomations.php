<?php

namespace App\Support;

use App\TaskBoard;

/**
 * Automações que os quadros já tinham, gravadas como regras editáveis na criação da tabela board_automations:
 *
 * - as três regras fixas que o Metrics aplicava em código (status "Novo" nas demandas novas do Funil, data de início ao
 *   entrar em andamento e data de conclusão ao implementar), com o mesmo comportamento: valem também na criação da task
 *   e só preenchem a data vazia;
 * - as automações dos quadros do Monday lidas pela API (board_automations, só leitura) em 03/12/2026, com o mesmo estado
 *   (ligada/desligada) que tinham lá. As do Monday que as fixas já cobrem (datas e status inicial do Funil) não se
 *   repetem; as que dependem de colunas apagadas no Monday (Backlog) e a "Data do registro" (no Metrics é a data de
 *   criação da task) ficaram de fora. A "Demanda validada vira item do Backlog" (desligada, criava uma cópia) saiu em
 *   15/12/2026 com o quadro único; nas bases antigas a migration 2026_12_15_142000 a desativa e tira a ação.
 *
 * As regras de datas repetidas em cada quadro ficam desligadas no Funil e no Backlog desde o quadro único (valem as de
 * Tarefas para todas as tasks), pela mesma migration.
 *
 * Com os 12 status (16/12/2026) as datas usam "Em andamento" e "Concluído", o Retrabalho dispara na volta de "Em QA" para
 * "Em andamento" e as encadeadas "QA aprovado vai para CR - Aguardando" e "CR aprovado vai para Aguardando Deploy" saíram
 * das instalações novas; nas bases antigas a migration 2026_12_17_100000 remapeia as regras e desliga as encadeadas.
 *
 * @phpstan-type DefaultRule array{board: TaskBoard, name: string, enabled: bool, trigger: array<string, mixed>, conditions: list<array<string, mixed>>, actions: list<array<string, mixed>>}
 */
class DefaultBoardAutomations
{
    /** Status inicial das demandas novas do Funil (padrão do quadro no Monday). */
    public const FUNNEL_INITIAL_STATUS = TaskStatuses::NEW;

    /** Status que significa trabalho começado (12 status oficiais, 16/12/2026). */
    public const IN_PROGRESS = [TaskStatuses::IN_PROGRESS];

    /** Status de concluído. */
    public const DONE = [TaskStatuses::DONE];

    /** Retrabalho: a task volta de "Em QA" para "Em andamento" (no lugar do antigo "QA - Reprovado"). */
    public const REWORK_TRIGGER = ['type' => 'field_changed', 'field' => 'status', 'from' => TaskStatuses::IN_QA, 'to' => TaskStatuses::IN_PROGRESS, 'on_create' => false];

    /** Modelo de descrição que a automação (desligada) do quadro Tarefas no Monday publicava na task nova. */
    public const TASK_TEMPLATE = "🎯 CONTEXTO\nPor que essa tarefa existe? Qual problema/dor resolve?\n...\n\n📦 ESCOPO\nO que inclui:\n* ...\n* ...\n\nO que NÃO inclui:\n* ...\n\n✅ CRITÉRIOS DE ACEITE\n* Qual o resultado esperado ?\n* ...\n\n🔗 DEPENDÊNCIAS / REFERÊNCIAS\nInfra   — \nCódigo  — Rafael\nQA      — Victor\nEscopo  — João\nLinks   — (PR, Figma, doc, issue relacionada)\n\n⚠️ RISCOS / OBSERVAÇÕES (opcional)\n...";

    /**
     * Regras na ordem em que rodam em cada quadro.
     *
     * @return list<DefaultRule>
     */
    public static function rules(): array
    {
        $rules = [[
            'board' => TaskBoard::Funnel,
            'name' => 'Demanda nova entra como Novo',
            'enabled' => true,
            'trigger' => ['type' => 'task_created'],
            'conditions' => [['field' => 'status', 'operator' => 'empty']],
            'actions' => [['type' => 'set_field', 'field' => 'status', 'value' => self::FUNNEL_INITIAL_STATUS]],
        ]];
        foreach (TaskBoard::cases() as $board) {
            $rules[] = [
                'board' => $board,
                'name' => 'Data de início ao entrar em andamento',
                'enabled' => true,
                'trigger' => ['type' => 'status_changed', 'to' => self::IN_PROGRESS, 'on_create' => true],
                'conditions' => [['field' => 'starts_on', 'operator' => 'empty']],
                'actions' => [['type' => 'set_field', 'field' => 'starts_on', 'value' => '@today']],
            ];
            $rules[] = [
                'board' => $board,
                'name' => 'Data de conclusão ao implementar',
                'enabled' => true,
                'trigger' => ['type' => 'status_changed', 'to' => self::DONE, 'on_create' => true],
                'conditions' => [['field' => 'completed_on', 'operator' => 'empty']],
                'actions' => [['type' => 'set_field', 'field' => 'completed_on', 'value' => '@today']],
            ];
        }

        return [...$rules, ...self::fromMonday()];
    }

    /**
     * Automações lidas dos quadros do Monday que as regras fixas não cobrem.
     *
     * @return list<DefaultRule>
     */
    private static function fromMonday(): array
    {
        return [
            [
                'board' => TaskBoard::Tasks,
                'name' => 'QA reprovado marca Retrabalho',
                'enabled' => true,
                'trigger' => self::REWORK_TRIGGER,
                'conditions' => [],
                'actions' => [['type' => 'set_field', 'field' => 'rework', 'value' => true]],
            ],
            [
                'board' => TaskBoard::Tasks,
                'name' => 'Modelo de descrição na task nova',
                'enabled' => false,
                'trigger' => ['type' => 'task_created'],
                'conditions' => [],
                'actions' => [['type' => 'comment', 'text' => self::TASK_TEMPLATE]],
            ],
        ];
    }
}
