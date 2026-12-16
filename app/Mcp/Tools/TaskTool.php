<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\MondayConnection;
use App\Models\User;
use App\Screen;
use App\Services\MondayService;
use App\TaskAction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use RuntimeException;

/**
 * Ferramenta do MCP que lê as opções ou altera cards do Monday com as mesmas regras da tela Tarefas: só aparece e só
 * responde para quem tem a permissão "Atualizar cards" e a tela Tarefas. A escrita vai direto para o Monday, assinada
 * no log da aplicação com a pessoa conectada. Com METRICS_TASKS_SOURCE=metrics, lê e grava nas tasks próprias do
 * Metrics (runOwn), com a permissão do quadro pela TaskPolicy e o histórico assinado pela pessoa do token.
 */
abstract class TaskTool extends Tool
{
    /** Formato do valor de cada tipo de campo, para a IA montar os campos de create-task e update-task. */
    public const FORMATS = [
        'status' => 'texto com um dos rótulos de options',
        'dropdown' => 'lista de rótulos de options',
        'text' => 'texto (até 2.000 caracteres)',
        'long_text' => 'texto longo (até 20.000 caracteres)',
        'numbers' => 'número (ex.: 8 ou 2.5)',
        'date' => 'data AAAA-MM-DD',
        'timeline' => 'objeto {"from": "AAAA-MM-DD", "to": "AAAA-MM-DD"}',
        'checkbox' => 'true ou false',
        'people' => 'lista de ids de pessoas de options',
        'board_relation' => 'lista de ids de itens de options (ex.: a sprint)',
        'link' => 'objeto {"url": "https://...", "text": "texto do link"}',
        'email' => 'e-mail',
    ];

    public function __construct(protected MondayService $monday) {}

    /**
     * Executa a ferramenta para a pessoa conectada.
     *
     * @return array<string, mixed>
     */
    abstract protected function run(Request $request, User $user, MondayConnection $connection): array;

    /**
     * Executa a ferramenta nas tasks próprias do Metrics.
     *
     * @return array<string, mixed>
     */
    abstract protected function runOwn(Request $request, User $user): array;

    /**
     * Ação de quadro que a ferramenta exige nas tasks próprias: ela aparece para quem pode fazê-la em algum quadro.
     */
    abstract protected function ownAction(): TaskAction;

    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();
        if (OwnTasks::enabled()) {
            return $user instanceof User && $user->canAccessScreen(Screen::RawData) && OwnTasks::allowedSomewhere($user, $this->ownAction());
        }

        return $user instanceof User && $user->canUpdateItems();
    }

    public function handle(Request $request): Response
    {
        if (OwnTasks::enabled()) {
            return $this->handleOwn($request);
        }
        $user = $request->user();
        if (! $user instanceof User || ! $user->canUpdateItems()) {
            return Response::error('Alterar cards pelo MCP exige a permissão "Atualizar cards" e a tela Tarefas no Yuv Sprint Metrics.');
        }
        $connection = MondayConnection::current();
        if (blank($connection->token) || blank($connection->board_id)) {
            return Response::error('Integração com o Monday não configurada.');
        }

        try {
            return Response::json($this->run($request, $user, $connection));
        } catch (RuntimeException $exception) {
            return Response::error($exception->getMessage());
        }
    }

    private function handleOwn(Request $request): Response
    {
        if (! $this->shouldRegister($request)) {
            return Response::error('Sua conta não tem essa permissão nas tasks do Metrics (tela Tarefas e a ação liberada nas permissões de tasks).');
        }

        try {
            return Response::json($this->runOwn($request, $request->user()));
        } catch (RuntimeException $exception) {
            return Response::error($exception->getMessage());
        }
    }

    /**
     * Regra de validação do id do card.
     *
     * @return list<string>
     */
    protected function itemIdRule(bool $required = true): array
    {
        return [$required ? 'required' : 'nullable', 'string', 'regex:/^\d{1,20}$/'];
    }

    protected function itemIdSchema(JsonSchema $schema): Type
    {
        return $schema->string()->description('Id do card no Monday (só números, como aparece no link do card).');
    }

    /**
     * Argumentos que identificam o card: o id no Monday ou, nas tasks próprias, o código no Metrics ou o id no Monday.
     *
     * @return array<string, Type>
     */
    protected function identifierSchema(JsonSchema $schema, bool $required = true): array
    {
        if (OwnTasks::enabled()) {
            return OwnTasks::identifierSchema($schema);
        }
        $itemId = $this->itemIdSchema($schema);

        return ['item_id' => $required ? $itemId->required() : $itemId];
    }

    protected function fieldsSchema(JsonSchema $schema): Type
    {
        return $schema->object()->description('Campos a preencher: a chave é o id ou o título do campo (de task-options) e o valor segue o "formato" informado lá. Valor vazio limpa o campo.');
    }
}
