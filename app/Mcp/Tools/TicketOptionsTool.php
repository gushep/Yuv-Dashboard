<?php

namespace App\Mcp\Tools;

use App\Models\MondayConnection;
use App\Models\User;
use App\Services\FeatureRequestService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

/**
 * Opções do formulário de demandas do Funil (as mesmas do botão Novo Ticket, opção Melhoria / Feature), para a IA
 * montar a demanda com rótulos que existem no Monday antes de chamar create-ticket. Exige a permissão de abrir tickets.
 */
#[Name('ticket-options')]
#[Description('Opções válidas para abrir uma demanda no Funil de Demandas: origem, tipo, módulo, quem é afetado, motivação, possível MRR, severidade, clientes já usados (para escrever o nome do cliente sempre do mesmo jeito) e o solicitante sugerido. Chame antes de create-ticket. Exige a permissão de abrir tickets.')]
#[IsReadOnly]
class TicketOptionsTool extends Tool
{
    public function __construct(private FeatureRequestService $requests) {}

    public function shouldRegister(Request $request): bool
    {
        return $request->user() instanceof User && $request->user()->canCreateTickets();
    }

    public function handle(Request $request): Response
    {
        if (! $this->shouldRegister($request)) {
            return Response::error('Sua conta não tem permissão para abrir tickets no Metrics.');
        }
        $connection = MondayConnection::current();
        if (blank($connection->token)) {
            return Response::error('Integração com o Monday não configurada.');
        }

        try {
            return Response::json([...$this->requests->options($connection), 'requester' => $request->user()->name]);
        } catch (RuntimeException $exception) {
            return Response::error($exception->getMessage());
        }
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
