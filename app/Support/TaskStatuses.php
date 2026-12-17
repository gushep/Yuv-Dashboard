<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Os 12 status oficiais das tasks (simplificação de 16/12/2026) e o DE/PARA dos nomes antigos, herdados do Monday.
 *
 * O histórico (task_events) continua com os nomes antigos: quem lê o histórico usa canonical() para comparar um nome
 * antigo com o novo. As regras dos indicadores (SprintRules) mantêm os nomes antigos nas listas, porque o significado
 * de alguns mudou (ex.: "Aguardando Deploy" era feito e não entregue; o destino "Em QA" é aberto).
 *
 * MAP é o destino padrão de cada nome antigo. Os casos condicionais (ex.: Validado → Priorizado quando já gerou task;
 * card ligado a sprint → A fazer) são decididos pela migração, não aqui.
 */
final class TaskStatuses
{
    public const NEW = 'Novo';

    public const IN_ANALYSIS = 'Em análise';

    public const AWAITING_INFO = 'Aguardando informações';

    public const ROADMAP = 'Roadmap';

    public const PRIORITIZED = 'Priorizado';

    public const BACKLOG = 'Backlog';

    public const TO_DO = 'A fazer';

    public const IN_PROGRESS = 'Em andamento';

    public const IN_QA = 'Em QA';

    public const BLOCKED = 'Bloqueado';

    public const DONE = 'Concluído';

    public const CANCELED = 'Cancelado';

    /** Os 12 status oficiais, na ordem do fluxo (é a ordem das colunas do Kanban). */
    public const OFFICIAL = [
        self::NEW, self::IN_ANALYSIS, self::AWAITING_INFO, self::ROADMAP, self::PRIORITIZED, self::BACKLOG,
        self::TO_DO, self::IN_PROGRESS, self::IN_QA, self::BLOCKED, self::DONE, self::CANCELED,
    ];

    /** Status permitidos para um card ligado a uma sprint (os mesmos das visões Sprint atual e Suporte). */
    public const SPRINT = [self::TO_DO, self::IN_PROGRESS, self::IN_QA, self::BLOCKED, self::DONE, self::CANCELED];

    /** Status da Triagem (fluxo de entrada de toda solicitação). */
    public const TRIAGE = [self::NEW, self::IN_ANALYSIS];

    /** Status do Roadmap de Produto. */
    public const PRODUCT_ROADMAP = [self::ROADMAP, self::PRIORITIZED];

    /** Cores padrão dos 12 status no catálogo (task_field_options). */
    public const COLORS = [
        self::NEW => '#579bfc', self::IN_ANALYSIS => '#fdab3d', self::AWAITING_INFO => '#df2f4a',
        self::ROADMAP => '#9d50dd', self::PRIORITIZED => '#216edf', self::BACKLOG => '#c4c4c4',
        self::TO_DO => '#757575', self::IN_PROGRESS => '#ff9f1a', self::IN_QA => '#401694',
        self::BLOCKED => '#bb3354', self::DONE => '#00c875', self::CANCELED => '#333333',
    ];

    /**
     * DE/PARA padrão: nome antigo => status oficial. Inclui os 36 status do catálogo antigo e os nomes que só aparecem
     * no histórico ("Aguardando revisão", "Pendente", "Action to Sprint").
     */
    public const MAP = [
        'Implementado' => self::DONE,
        'Adicionado no backlog' => self::DONE,
        'Adicionado ao Backlog' => self::DONE,
        'Validado' => self::ROADMAP,
        'Em progresso' => self::IN_PROGRESS,
        'Próx. Sprint' => self::BACKLOG,
        'QA - Testes' => self::IN_QA,
        'Aguardando Deploy' => self::IN_QA,
        'Parado' => self::BLOCKED,
        'Novo' => self::NEW,
        'Backlog' => self::BACKLOG,
        'Pronto para começar' => self::TO_DO,
        'Pronto pra começar' => self::TO_DO,
        'Pronto para iniciar' => self::TO_DO,
        'Pronto pra iniciar' => self::TO_DO,
        'Mockup Pendente' => self::PRIORITIZED,
        'QA - Reprovado' => self::IN_PROGRESS,
        'Necessita Informações' => self::AWAITING_INFO,
        'Limitação Externa' => self::BLOCKED,
        'Descontinuado' => self::CANCELED,
        'Aguardando Validação' => self::IN_ANALYSIS,
        'CR - Aguardando' => self::IN_QA,
        'Dependencia externa' => self::BLOCKED,
        'Ag. Validação' => self::IN_ANALYSIS,
        'Bloqueado' => self::BLOCKED,
        'Despriorizado' => self::ROADMAP,
        'QA - Aprovado' => self::IN_QA,
        'Escopo Tecnico' => self::PRIORITIZED,
        'Cancelado' => self::CANCELED,
        // Sem tasks no levantamento; o destino serve só para ler o histórico.
        'Falta Escopo' => self::PRIORITIZED,
        'CR - Aprovado' => self::IN_QA,
        'CR - Reprovado' => self::IN_PROGRESS,
        'Pendente Samax' => self::BLOCKED,
        'Refinar' => self::PRIORITIZED,
        'Pendente CS/Suporte' => self::BLOCKED,
        'Suporte' => self::TO_DO,
        'Preparado' => self::BACKLOG,
        'Mockup' => self::PRIORITIZED,
        'Refinamento Tecnico' => self::PRIORITIZED,
        // Só no histórico.
        'Aguardando revisão' => self::IN_QA,
        'Pendente' => self::TO_DO,
        'Action to Sprint' => self::TO_DO,
        'Impedido' => self::BLOCKED,
        'Em desenvolvimento' => self::IN_PROGRESS,
        'Fazendo' => self::IN_PROGRESS,
        // Rótulos atuais de opções renomeadas ou criadas na tela. O histórico só guarda o nome, sem o id.
        'Pronto p/ Começar' => self::TO_DO,
        'Pausado' => self::BLOCKED,
        'Extendido p/ Próx. Sprint' => self::BACKLOG,
        'Necessita Refinamento' => self::PRIORITIZED,
        'Adicionar Mockup' => self::PRIORITIZED,
        'Em Fase de Testes' => self::IN_QA,
    ];

    /**
     * Id da opção no catálogo global (task_field_options) => nome em MAP cujas regras valem para ela. O rótulo de uma
     * opção pode ser renomeado na tela e o id não muda, então a migração decide por aqui; o nome gravado só vale quando
     * não há opção com esse rótulo.
     */
    public const OPTION_IDS = [
        64 => 'Validado',
        65 => 'Novo',
        66 => 'Aguardando Validação',
        67 => 'Necessita Informações',
        68 => 'Dependencia externa',
        69 => 'Descontinuado',
        70 => 'Mockup Pendente',
        71 => 'Adicionado no backlog',
        73 => 'Pronto para começar',
        74 => 'Em progresso',
        75 => 'Falta Escopo',
        76 => 'Implementado',
        77 => 'Parado',
        78 => 'Escopo Tecnico',
        79 => 'Backlog',
        80 => 'Despriorizado',
        81 => 'Limitação Externa',
        82 => 'Próx. Sprint',
        83 => 'Aguardando Deploy',
        84 => 'QA - Aprovado',
        85 => 'QA - Reprovado',
        86 => 'QA - Testes',
        87 => 'CR - Aguardando',
        88 => 'CR - Aprovado',
        89 => 'CR - Reprovado',
        90 => 'Pendente Samax',
        91 => 'Refinar',
        92 => 'Pendente CS/Suporte',
        93 => 'Cancelado',
        94 => 'Bloqueado',
        95 => 'Suporte',
        96 => 'Mockup',
        120 => 'QA - Testes',
    ];

    /** Status oficial equivalente a um nome (antigo ou novo, sem diferença de acento/caixa); null se desconhecido. */
    public static function canonical(?string $status): ?string
    {
        $key = self::key($status);
        if ($key === '') {
            return null;
        }
        foreach (self::OFFICIAL as $official) {
            if (self::key($official) === $key) {
                return $official;
            }
        }
        foreach (self::MAP as $old => $new) {
            if (self::key($old) === $key) {
                return $new;
            }
        }

        return null;
    }

    /** Se dois nomes (antigos ou novos) representam o mesmo status oficial. */
    public static function same(?string $first, ?string $second): bool
    {
        $canonical = self::canonical($first);

        return $canonical !== null && $canonical === self::canonical($second);
    }

    public static function isOfficial(?string $status): bool
    {
        return in_array($status, self::OFFICIAL, true);
    }

    /** Se o status pode ficar num card ligado a uma sprint. */
    public static function allowedInSprint(?string $status): bool
    {
        return in_array(self::canonical($status), self::SPRINT, true);
    }

    /** Minúsculas, sem acento e sem espaços repetidos. */
    private static function key(?string $status): string
    {
        return (string) preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii(trim((string) $status))));
    }
}
