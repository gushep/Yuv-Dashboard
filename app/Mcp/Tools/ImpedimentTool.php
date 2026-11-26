<?php

namespace App\Mcp\Tools;

use App\Models\DailyAction;
use App\Screen;
use App\Services\DailyService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use RuntimeException;

/**
 * Pendências e impedimentos da Daily Scrum pelo MCP: as mesmas ações da tela Daily (abrir, concluir e reabrir), com a
 * mesma permissão de tela. Avisar e publicar no card do Monday continua exigindo a permissão "Atualizar cards".
 */
abstract class ImpedimentTool extends ScreenTool
{
    public function __construct(protected DailyService $daily) {}

    protected function screen(): Screen
    {
        return Screen::DailyScrum;
    }

    /** Impedimento pelo id informado em action_id (o id que daily-actions devolve). */
    protected function action(Request $request): DailyAction
    {
        $data = $request->validate(['action_id' => ['required', 'integer', 'min:1']], [
            'action_id.required' => 'Informe o id do impedimento (o "id" que daily-actions devolve).',
        ]);

        return DailyAction::query()->find($data['action_id']) ?? throw new RuntimeException('Impedimento não encontrado.');
    }

    protected function actionIdSchema(JsonSchema $schema): Type
    {
        return $schema->integer()->min(1)->description('Id do impedimento (o "id" das ações em daily-actions).');
    }

    /**
     * Impedimento no formato de daily-actions.
     *
     * @return array<string, mixed>
     */
    protected function present(DailyAction $action): array
    {
        return $this->daily->present($action->fresh(['daily', 'responsible', 'opener', 'closer', 'events.user']));
    }
}
