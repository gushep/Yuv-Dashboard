<?php

namespace App\Support;

use App\Models\TaskFieldOption;
use App\Services\SupportTicketService;
use App\TaskBoard;

/**
 * Rótulos da coluna Planejada de um quadro. Regra desde 14/12/2026: task com sprint nunca fica com a Planejada vazia;
 * quem entra na sprint pela planning ("Planejar na sprint" do Backlog) é "Planejada", e todo o resto (suporte, edição,
 * automação, MCP, formulário) é "Não Planejado". Sem opções cadastradas no quadro, o campo é livre e vale o rótulo
 * padrão; com opções e nenhum equivalente, devolve null (não há o que gravar).
 */
final class PlannedLabel
{
    public const PLANNED = 'Planejada';

    public static function planned(TaskBoard $board): ?string
    {
        return self::match($board, self::PLANNED, fn (string $normalized): bool => in_array($normalized, ['planejada', 'planejado'], true));
    }

    public static function unplanned(TaskBoard $board): ?string
    {
        return self::match($board, SupportTicketService::UNPLANNED, fn (string $normalized): bool => str_starts_with($normalized, 'nao planejad'));
    }

    /**
     * @param  callable(string): bool  $matches  recebe o rótulo normalizado (SprintRules::normalize)
     */
    private static function match(TaskBoard $board, string $default, callable $matches): ?string
    {
        $labels = array_column(TaskFieldOption::labels('planned', $board), 'label');
        if ($labels === []) {
            return $default;
        }

        return collect($labels)->first(fn (string $label): bool => $matches(SprintRules::normalize($label)));
    }
}
