<?php

namespace Tests\Unit;

use App\Support\SprintRules;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class SprintRulesTest extends TestCase
{
    #[TestWith(['Melhoria', 'Planejada', 'planned'])]
    #[TestWith(['Bug', ' planejada ', 'planned'])]
    #[TestWith(['Melhoria', 'Não Planejado', 'unplanned'])]
    #[TestWith(['Melhoria', '', 'unplanned'])]
    #[TestWith(['Suporte', 'Não Planejado', 'support'])]
    #[TestWith(['suporte', 'Planejada', 'support'])]
    public function test_card_origin_puts_support_ahead_of_the_planned_column(string $type, string $planned, string $expected): void
    {
        $this->assertSame($expected, SprintRules::category($type, $planned));
    }

    /**
     * Os 12 status novos e os nomes antigos que continuam no histórico (sprints encerradas): [done, open, inTest,
     * notStarted, blocked, removed, devFinished, stage].
     */
    #[TestWith(['Concluído', true, false, false, false, false, false, true, 'done'])]
    #[TestWith(['Em QA', false, true, true, false, false, false, true, 'test'])]
    #[TestWith(['A fazer', false, true, false, true, false, false, false, 'backlog'])]
    #[TestWith(['Em andamento', false, true, false, false, false, false, false, 'progress'])]
    #[TestWith(['Bloqueado', false, true, false, false, true, false, false, 'progress'])]
    #[TestWith(['Cancelado', false, false, false, false, false, true, false, 'done'])]
    #[TestWith(['Backlog', false, true, false, true, false, false, false, 'backlog'])]
    #[TestWith(['Implementado', true, false, false, false, false, false, true, 'done'])]
    #[TestWith(['QA - Testes', false, true, true, false, false, false, true, 'test'])]
    #[TestWith(['QA - Reprovado', false, true, true, false, false, false, false, 'test'])]
    #[TestWith(['QA - Aprovado', false, false, true, false, false, false, true, 'test'])]
    #[TestWith(['Aguardando Deploy', false, false, false, false, false, false, true, 'progress'])]
    #[TestWith(['Pronto para começar', false, true, false, true, false, false, false, 'backlog'])]
    #[TestWith(['Dependencia externa', false, true, false, false, true, false, false, 'progress'])]
    #[TestWith(['Pendente Samax', false, true, false, false, true, false, false, 'progress'])]
    #[TestWith(['Descontinuado', false, false, false, false, false, true, false, 'done'])]
    public function test_rules_understand_the_new_and_the_old_status_names(string $status, bool $done, bool $open, bool $inTest, bool $notStarted, bool $blocked, bool $removed, bool $devFinished, string $stage): void
    {
        $this->assertSame(
            [$done, $open, $inTest, $notStarted, $blocked, $removed, $devFinished, $stage],
            [SprintRules::isDone($status), SprintRules::isOpen($status), SprintRules::isInTest($status), SprintRules::isNotStarted($status),
                SprintRules::isBlocked($status), SprintRules::isRemoved($status), SprintRules::isDevFinished($status), SprintRules::stage($status)],
        );
    }

    public function test_em_qa_is_open_and_not_done_not_delivered(): void
    {
        $this->assertFalse(SprintRules::isDoneNotDelivered('Em QA'));
        $this->assertTrue(SprintRules::isDoneNotDelivered('Aguardando Deploy'));
    }
}
