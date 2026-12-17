<?php

namespace App\Mcp\Tools;

use App\Models\MondayConnection;
use App\Models\User;
use App\Services\FeatureRequestService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

/**
 * Abre uma demanda no Funil de Demandas pelo MCP, com os mesmos campos e regras do botão Novo Ticket (opção
 * Melhoria / Feature): status de entrada "Novo" (Triagem) e a data de hoje como Data do registro. Não anexa evidências.
 * Exige a permissão de abrir tickets.
 */
#[Name('create-ticket')]
#[Description('Abre uma demanda (Melhoria / Feature) no Funil de Demandas do Monday, com status "Novo". Antes, chame ticket-options para usar rótulos válidos, mostre os dados à pessoa e só crie depois que ela confirmar. Bug não é aceito aqui: problema em produção é ticket de Sustentação (Tipo "Suporte", status "A fazer", na sprint atual), aberto pelo Novo Ticket ou pelo formulário de suporte. Não anexa arquivos: as evidências são anexadas depois, direto no Monday. Devolve o id e o link do card criado. Exige a permissão de abrir tickets.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class CreateTicketTool extends Tool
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
        /** @var User $user */
        $user = $request->user();
        $long = ['required', 'string', 'max:2000'];
        $optionalLong = ['nullable', 'string', 'max:2000'];
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'requester' => ['nullable', 'string', 'max:255'],
            'client' => ['required', 'string', 'max:255'],
            'origin' => ['required', 'string', 'max:255'],
            'type' => ['required', 'string', 'max:255'],
            'module' => ['required', 'string', 'max:255'],
            'description' => $long,
            'affected' => ['required', 'array', 'min:1'],
            'affected.*' => ['string', 'max:255'],
            'solution' => $optionalLong,
            'requirements' => $optionalLong,
            'motivation' => ['required', 'string', 'max:255'],
            'mrr' => ['nullable', 'string', 'max:255'],
            'severity' => ['required', 'string', 'max:255'],
        ], [
            'title.required' => 'Informe o título.',
            'title.max' => 'O título deve ter no máximo 255 caracteres.',
            'client.required' => 'Informe o cliente.',
            'client.max' => 'O cliente deve ter no máximo 255 caracteres.',
            'origin.required' => 'Selecione a origem.',
            'type.required' => 'Selecione o tipo.',
            'module.required' => 'Selecione o módulo.',
            'description.required' => 'Descreva a demanda.',
            'affected.required' => 'Selecione quem é afetado.',
            'motivation.required' => 'Selecione a motivação para o negócio.',
            'severity.required' => 'Selecione a severidade.',
            'description.max' => 'A descrição deve ter no máximo 2.000 caracteres.',
            'solution.max' => 'A solução proposta deve ter no máximo 2.000 caracteres.',
            'requirements.max' => 'Os requisitos devem ter no máximo 2.000 caracteres.',
        ]);
        $connection = MondayConnection::current();
        if (blank($connection->token)) {
            return Response::error('Integração com o Monday não configurada.');
        }
        $trimmed = array_map(fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $data);

        try {
            $created = $this->requests->create($connection, [
                ...$trimmed,
                'requester' => ($trimmed['requester'] ?? '') !== '' ? $trimmed['requester'] : $user->name,
                'solution' => $trimmed['solution'] ?? '', 'requirements' => $trimmed['requirements'] ?? '', 'mrr' => $trimmed['mrr'] ?? '',
                'affected' => array_values(array_unique($data['affected'])),
            ]);
        } catch (RuntimeException $exception) {
            return Response::error($exception->getMessage());
        }
        Log::info('Demanda aberta pelo MCP.', ['item' => $created['id'], 'user' => $user->email]);

        return Response::json(['created' => true, ...$created]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->description('Título da demanda.')->required(),
            'requester' => $schema->string()->description('Nome do solicitante. Sem informar, usa o nome da pessoa conectada.'),
            'client' => $schema->string()->description('Cliente, escrito como na lista clients de ticket-options quando já existir.')->required(),
            'origin' => $schema->string()->description('Origem (um dos rótulos de ticket-options).')->required(),
            'type' => $schema->string()->description('Tipo (um dos rótulos de ticket-options; Bug não é aceito: vira ticket de Sustentação, Tipo Suporte).')->required(),
            'module' => $schema->string()->description('Módulo (um dos rótulos de ticket-options).')->required(),
            'description' => $schema->string()->description('Descrição da demanda (até 2.000 caracteres).')->required(),
            'affected' => $schema->array()->items($schema->string())->description('Quem é afetado (um ou mais rótulos de ticket-options).')->required(),
            'solution' => $schema->string()->description('Solução proposta (opcional).'),
            'requirements' => $schema->string()->description('Requisitos (opcional).'),
            'motivation' => $schema->string()->description('Motivação da demanda para o negócio (um dos rótulos de ticket-options).')->required(),
            'mrr' => $schema->string()->description('Possível MRR (opcional; um dos rótulos de ticket-options).'),
            'severity' => $schema->string()->description('Severidade (um dos rótulos de ticket-options).')->required(),
        ];
    }
}
