<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\User;
use App\Screen;
use App\TaskAction;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use RuntimeException;

/**
 * Ferramenta do MCP que só existe com as tasks próprias do Metrics (METRICS_TASKS_SOURCE=metrics): aparece para quem
 * tem a tela Tarefas e a ação liberada nas permissões de tasks; a permissão na task é conferida pela TaskPolicy em cada chamada.
 */
abstract class OwnTaskTool extends Tool
{
    /**
     * Executa a ferramenta para a pessoa conectada.
     *
     * @return array<string, mixed>
     */
    abstract protected function run(Request $request, User $user): array;

    /** Ação de quadro que a ferramenta exige. */
    abstract protected function action(): TaskAction;

    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return OwnTasks::enabled() && $user instanceof User && $user->canAccessScreen(Screen::RawData) && OwnTasks::allowedSomewhere($user, $this->action());
    }

    public function handle(Request $request): Response
    {
        if (! OwnTasks::enabled()) {
            return Response::error('As tasks próprias do Metrics ainda não estão ligadas; use as ferramentas de cards do Monday.');
        }
        if (! $this->shouldRegister($request)) {
            return Response::error('Sua conta não tem essa permissão nas tasks do Metrics (tela Tarefas e a ação liberada nas permissões de tasks).');
        }

        try {
            return Response::json($this->run($request, $request->user()));
        } catch (RuntimeException $exception) {
            return Response::error($exception->getMessage());
        }
    }
}
