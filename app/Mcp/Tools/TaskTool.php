<?php

namespace App\Mcp\Tools;

use App\Models\MondayConnection;
use App\Models\User;
use App\Services\MondayService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use RuntimeException;

/**
 * Ferramenta do MCP que lê as opções ou altera cards do Monday com as mesmas regras da tela Tarefas: só aparece e só
 * responde para quem tem a permissão "Atualizar cards" e a tela Tarefas. A escrita vai direto para o Monday, assinada
 * no log da aplicação com a pessoa conectada.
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

    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof User && $user->canUpdateItems();
    }

    public function handle(Request $request): Response
    {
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

    protected function fieldsSchema(JsonSchema $schema): Type
    {
        return $schema->object()->description('Campos a preencher: a chave é o id ou o título do campo (de task-options) e o valor segue o "formato" informado lá. Valor vazio limpa o campo.');
    }
}
