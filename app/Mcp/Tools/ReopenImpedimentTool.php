<?php

namespace App\Mcp\Tools;

use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Reabre uma pendência ou impedimento concluído: volta às pendências e a conclusão anterior fica no histórico.
 */
#[Name('reopen-impediment')]
#[Description('Reabre uma pendência ou impedimento concluído da Daily (id de daily-actions): volta às pendências e a resolução anterior fica no histórico. Confirme com a pessoa antes. Exige acesso à tela Daily Scrum.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class ReopenImpedimentTool extends ImpedimentTool
{
    protected function data(Request $request, User $user): array
    {
        $action = $this->daily->reopen($user, $this->action($request));

        return ['reopened' => true, 'impediment' => $this->present($action)];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['action_id' => $this->actionIdSchema($schema)->required()];
    }
}
