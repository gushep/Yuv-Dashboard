<?php

namespace Tests\Feature;

use App\Mcp\Tools\CreateTicketTool;
use App\Mcp\Tools\TicketOptionsTool;
use App\Models\MondayConnection;
use App\Models\User;
use App\Screen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Server;
use Tests\TestCase;

class McpTicketToolsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $connection = MondayConnection::current();
        $connection->forceFill(['board_id' => '123', 'roadmap_board_id' => '999', 'token' => 'token-secreto'])->save();
        Http::preventStrayRequests();
    }

    public function test_ticket_tools_are_hidden_and_refused_without_the_ticket_permission(): void
    {
        $user = User::factory()->withScreens(Screen::RawData)->create();

        TicketToolsTestServer::actingAs($user)->tools()->assertNotRegistered([TicketOptionsTool::class, CreateTicketTool::class]);
        TicketToolsTestServer::actingAs($user)->tool(TicketOptionsTool::class)->assertHasErrors();
        TicketToolsTestServer::actingAs($user)->tool(CreateTicketTool::class, $this->ticket())->assertHasErrors();
        Http::assertNothingSent();
    }

    public function test_options_bring_the_funnel_labels_and_the_suggested_requester(): void
    {
        Http::fake(['api.monday.com/v2' => Http::response($this->boardResponse())]);

        TicketToolsTestServer::actingAs($this->ticketUser())->tool(TicketOptionsTool::class)->assertOk()
            ->assertSee(['"requester":"Ana Produto"', '"status":"Novo"', '"type":["Feature","Melhoria"]', '"severity":["Alta","Média"]']);
    }

    public function test_create_ticket_opens_the_demand_in_the_funnel_with_status_new_and_returns_its_link(): void
    {
        $this->travelTo('2026-11-18 10:00:00');
        Http::fakeSequence('api.monday.com/v2')
            ->push($this->boardResponse())
            ->push(['data' => ['create_item' => ['id' => '701', 'url' => 'https://monday.com/boards/999/pulses/701']]]);

        TicketToolsTestServer::actingAs($this->ticketUser())->tool(CreateTicketTool::class, $this->ticket(['requester' => null]))->assertOk()
            ->assertSee(['"id":"701"', 'monday.com/boards/999/pulses/701', 'Funil de Demandas']);

        Http::assertSent(function (Request $request): bool {
            if (! str_starts_with((string) $request['query'], 'mutation')) {
                return false;
            }
            $values = json_decode($request['variables']['values'], true);
            $this->assertSame(['999', 'Filtro por modelo'], [$request['variables']['board'], $request['variables']['name']]);
            $this->assertSame(['label' => 'Novo'], $values['status']);
            $this->assertSame('Ana Produto', $values['text_req']);
            $this->assertSame(['labels' => ['Base Toda']], $values['drop_aff']);
            $this->assertSame(['date' => '2026-11-18'], $values['date']);

            return true;
        });
    }

    public function test_invalid_option_is_refused_without_creating_the_item(): void
    {
        Http::fake(['api.monday.com/v2' => Http::response($this->boardResponse())]);

        TicketToolsTestServer::actingAs($this->ticketUser())->tool(CreateTicketTool::class, $this->ticket(['type' => 'Bug']))
            ->assertHasErrors(['Tipo inválido(a) para o Funil de Demandas.']);
        Http::assertNotSent(fn (Request $request): bool => str_starts_with((string) $request['query'], 'mutation'));
    }

    public function test_required_fields_are_validated_before_calling_monday(): void
    {
        TicketToolsTestServer::actingAs($this->ticketUser())->tool(CreateTicketTool::class, $this->ticket(['title' => '', 'affected' => []]))
            ->assertHasErrors(['Informe o título.', 'Selecione quem é afetado.']);
        Http::assertNothingSent();
    }

    private function ticketUser(): User
    {
        return User::factory()->withScreens(Screen::RawData)->canCreateTickets()->create(['name' => 'Ana Produto']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function ticket(array $overrides = []): array
    {
        return [
            'title' => 'Filtro por modelo', 'requester' => 'Joana CS', 'client' => 'Transportadora Alfa', 'origin' => 'CS',
            'type' => 'Melhoria', 'module' => 'Relatorios', 'description' => 'Clientes não filtram alarmes por modelo.',
            'affected' => ['Base Toda'], 'motivation' => 'Retenção', 'severity' => 'Média', ...$overrides,
        ];
    }

    /**
     * Funil de Demandas com as colunas do formulário de demandas.
     *
     * @return array<string, mixed>
     */
    private function boardResponse(): array
    {
        $status = fn (string $id, string $title, array $labels): array => ['id' => $id, 'title' => $title, 'type' => 'status', 'settings_str' => json_encode(['labels' => $labels])];
        $text = fn (string $id, string $title, string $type = 'text'): array => ['id' => $id, 'title' => $title, 'type' => $type, 'settings_str' => '{}'];

        return ['data' => ['boards' => [[
            'name' => 'Funil de Demandas',
            'columns' => [
                $status('impact', 'Impacto', ['0' => 'Alta', '2' => 'Média']),
                $text('long_desc', 'Descrição da demanda', 'long_text'),
                $status('status', 'Status', ['1' => 'Validado', '9' => 'Novo']),
                $status('origin', 'Origem', ['2' => 'CS']),
                $status('module', 'Modulo', ['5' => 'Relatorios']),
                $text('text_req', 'Nome solicitante'),
                $text('text_cli', 'Cliente'),
                $status('type', 'Tipo', ['0' => 'Feature', '1' => 'Melhoria', '2' => 'Bug']),
                $text('date', 'Data do registro', 'date'),
                $text('long_sol', 'Solução proposta', 'long_text'),
                $text('long_req', 'Requisitos', 'long_text'),
                ['id' => 'drop_aff', 'title' => 'Quem é afetado?', 'type' => 'dropdown', 'settings_str' => json_encode(['labels' => [['id' => 0, 'name' => 'Base Toda']]])],
                $text('file_ev', 'Evidências', 'file'),
                $status('motivation', 'Motivação da demanda para o negócio', ['2' => 'Retenção']),
                $status('mrr', 'Possível MRR', ['4' => 'Sem receita direta']),
            ],
        ]]]];
    }
}

class TicketToolsTestServer extends Server
{
    protected array $tools = [TicketOptionsTool::class, CreateTicketTool::class];
}
