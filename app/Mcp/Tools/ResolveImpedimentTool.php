<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\DailyAction;
use App\Models\MondayConnection;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Conclui uma pendência ou impedimento da Daily com a resolução. Com card ligado, publica a resolução no card (padrão
 * quando a pessoa tem a permissão "Atualizar cards"). Não altera o status do card.
 */
#[Name('resolve-impediment')]
#[Description('Conclui uma pendência ou impedimento da Daily (id de daily-actions) com a resolução. Se o impedimento tem card e a pessoa tem a permissão de atualizar cards, a resolução é comentada no card (publish=false para não comentar). Não muda o status do card. Mostre a resolução à pessoa e só conclua depois que ela confirmar. Exige acesso à tela Daily Scrum.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class ResolveImpedimentTool extends ImpedimentTool
{
    protected function data(Request $request, User $user): array
    {
        $action = $this->action($request);
        $data = $request->validate([
            'resolution' => ['required', 'string', 'max:4000'],
            'publish' => ['nullable', 'boolean'],
        ], [
            'resolution.required' => 'Descreva a resolução para concluir.',
            'resolution.max' => 'A resolução deve ter no máximo 4.000 caracteres.',
        ]);
        if (OwnTasks::enabled()) {
            return $this->resolveOwn($action, $user, $data['resolution'], $data['publish'] ?? true);
        }
        $publish = $data['publish'] ?? ($action->item_id !== null && $user->canPublishDailyResolutions());
        $action = $this->daily->complete($this->connection(), $user, $action, $data['resolution'], (bool) $publish);

        return ['resolved' => true, 'impediment' => $this->present($action)];
    }

    public function description(): string
    {
        return OwnTasks::enabled()
            ? 'Conclui uma pendência ou impedimento da Daily (id de daily-actions) com a resolução. Se o impedimento está ligado a uma task do Metrics e a pessoa pode comentar no quadro dela, a resolução é comentada na task (publish=false para não comentar). Não muda o status da task. Mostre a resolução à pessoa e só conclua depois que ela confirmar. Exige acesso à tela Daily Scrum.'
            : parent::description();
    }

    /**
     * Conclui sem passar pelo Monday e, se pedido, comenta a resolução na task própria ligada.
     *
     * @return array<string, mixed>
     */
    private function resolveOwn(DailyAction $action, User $user, string $resolution, bool $publish): array
    {
        $action = $this->daily->complete(MondayConnection::current(), $user, $action, $resolution, false);
        $task = $publish ? $this->linkedTask($action) : null;
        $commentId = null;
        if ($task !== null) {
            $action->loadMissing('daily');
            $commentId = $this->commentOnTask($action, $user, $task, implode("\n", [
                '✅ DAILY SCRUM — RESOLUÇÃO DE PENDÊNCIA',
                '🔴 Questão: '.$action->description,
                '🟢 Resolução: '.$action->resolution,
                '🙋 Concluída por: '.$user->name.' · Sprint '.$action->sprint,
            ]), 'publish_status');
        }

        return ['resolved' => true, ...($task ? ['taskId' => $task->id, 'commentId' => $commentId] : []), 'impediment' => $this->present($action)];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action_id' => $this->actionIdSchema($schema)->required(),
            'resolution' => $schema->string()->description('Resolução (até 4.000 caracteres).')->required(),
            'publish' => $schema->boolean()->description('Comentar a resolução no card ligado. Sem informar: comenta quando há card e a pessoa tem a permissão de atualizar cards.'),
        ];
    }
}
