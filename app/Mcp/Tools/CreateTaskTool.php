<?php

namespace App\Mcp\Tools;

use App\Models\MondayConnection;
use App\Models\User;
use App\Services\MondaySnapshotService;
use App\Services\SupportTicketService;
use App\Support\SprintRules;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

/**
 * Cria um card no quadro de Tarefas com os campos informados; sem eles, entra na sprint ativa, em Backlog e como não
 * planejado. Como o Monday registra o dono do token como criador, um comentário no card identifica quem criou pelo MCP.
 */
#[Name('create-task')]
#[Description('Cria um card no quadro de Tarefas do Monday com o nome e os campos informados (Status, Tipo, Prioridade, Sprint, Responsável, estimativa etc.). Sem informar, o card entra na sprint ativa, com Status Backlog e Planejada "Não Planejado"; campos enviados prevalecem. Antes, chame task-options para usar campos e opções válidos, mostre à pessoa o card que será criado e só crie depois que ela confirmar. Devolve o id e o link do card. Exige a permissão de atualizar cards.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class CreateTaskTool extends TaskTool
{
    protected function run(Request $request, User $user, MondayConnection $connection): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'fields' => ['nullable', 'array', 'max:40'],
        ], [
            'name.required' => 'Informe o nome do card.',
            'name.max' => 'O nome deve ter no máximo 255 caracteres.',
            'fields.array' => 'Informe os campos como um objeto {campo: valor}.',
        ]);
        $created = $this->monday->createItem((string) $connection->token, (string) $connection->board_id, $data['name'], $data['fields'] ?? [], $this->defaults($connection));
        app(MondaySnapshotService::class)->markStale();
        try {
            $this->monday->postComment((string) $connection->token, [(string) $connection->board_id], $created['id'], 'Card criado pelo MCP do Yuv Sprint Metrics.', $user->name);
        } catch (RuntimeException $exception) {
            report($exception);
        }
        Log::info('Card criado pelo MCP.', ['item' => $created['id'], 'user' => $user->email]);

        return ['created' => true, 'quadro' => 'Tarefas', ...$created];
    }

    /**
     * Padrões do card quando os campos não vierem: a sprint ativa, Status Backlog e Planejada "Não Planejado" (as
     * colunas mapeadas nas Configurações), como o Novo Ticket.
     *
     * @return array<string, mixed>
     */
    private function defaults(MondayConnection $connection): array
    {
        $map = $connection->column_map ?? [];

        return array_filter([
            $map['Status'] ?? '' => SupportTicketService::STATUS,
            $map['Sprint'] ?? '' => fn (): array => [app(SupportTicketService::class)->currentSprint($connection)['itemId']],
            $map['Planejada'] ?? '' => fn (array $column): string => collect($this->monday->statusOptions($column))->pluck('label')
                ->first(fn (string $label): bool => str_starts_with(SprintRules::normalize($label), 'nao planejad')) ?? SupportTicketService::UNPLANNED,
        ], fn (mixed $value, string $column): bool => $column !== '', ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Nome do card.')->required(),
            'fields' => $this->fieldsSchema($schema),
        ];
    }
}
