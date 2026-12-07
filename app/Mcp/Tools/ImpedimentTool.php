<?php

namespace App\Mcp\Tools;

use App\Models\DailyAction;
use App\Models\Task;
use App\Models\User;
use App\Screen;
use App\Services\DailyService;
use App\Services\TaskCommentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use RuntimeException;

/**
 * Pendências e impedimentos da Daily Scrum pelo MCP: as mesmas ações da tela Daily (abrir, concluir e reabrir), com a
 * mesma permissão de tela. Avisar e publicar no card do Monday continua exigindo a permissão "Atualizar cards". Com as
 * tasks próprias (METRICS_TASKS_SOURCE=metrics), o impedimento se liga a uma task do Metrics e o aviso e a resolução
 * viram comentários na task (permissão de comentar no quadro), sem passar pelo Monday.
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
     * Task própria ligada ao impedimento (pelo id do card no Monday que ela espelha ou pelo código no Metrics).
     */
    protected function linkedTask(DailyAction $action): ?Task
    {
        if ($action->item_id === null) {
            return null;
        }

        return Task::query()->where('monday_item_id', (string) $action->item_id)->first()
            ?? (ctype_digit((string) $action->item_id) ? Task::query()->find((int) $action->item_id) : null);
    }

    /**
     * Comenta na task própria ligada ao impedimento, como a pessoa conectada, e marca o aviso ou a publicação como
     * feitos (para a Daily não oferecer publicar no Monday). Sem permissão de comentar no quadro, não comenta.
     *
     * @param  'notice_status'|'publish_status'  $statusColumn
     */
    protected function commentOnTask(DailyAction $action, User $user, Task $task, string $body, string $statusColumn): ?int
    {
        if (! $user->can('comment', $task)) {
            return null;
        }
        $comment = app(TaskCommentService::class)->create($task, $user, $body);
        $action->update([$statusColumn => DailyAction::PUBLISHED]);

        return $comment->id;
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
