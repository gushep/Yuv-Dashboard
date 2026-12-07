<?php

namespace App\Mcp\Servers;

use App\Mcp\Prompts\ConsultingScopePrompt;
use App\Mcp\Resources\ConsultingMethodResource;
use App\Mcp\Tools\ArchiveTaskTool;
use App\Mcp\Tools\BoardAutomationsTool;
use App\Mcp\Tools\BoardItemsTool;
use App\Mcp\Tools\BoardsTool;
use App\Mcp\Tools\BoardSummaryTool;
use App\Mcp\Tools\BurndownTool;
use App\Mcp\Tools\CapacityTool;
use App\Mcp\Tools\CardDetailsTool;
use App\Mcp\Tools\CardsTool;
use App\Mcp\Tools\ClientReportTool;
use App\Mcp\Tools\CommentTaskTool;
use App\Mcp\Tools\ControlTowerTool;
use App\Mcp\Tools\CreateTaskTool;
use App\Mcp\Tools\CreateTicketTool;
use App\Mcp\Tools\CurrentAccountTool;
use App\Mcp\Tools\DailyActionsTool;
use App\Mcp\Tools\DailyMetricsTool;
use App\Mcp\Tools\DashboardTool;
use App\Mcp\Tools\EpicsTool;
use App\Mcp\Tools\FirefighterPanelTool;
use App\Mcp\Tools\ForecastTool;
use App\Mcp\Tools\GenerateTaskTool;
use App\Mcp\Tools\HourConsumptionTool;
use App\Mcp\Tools\ListTasksTool;
use App\Mcp\Tools\MondayCardTool;
use App\Mcp\Tools\MoveTaskTool;
use App\Mcp\Tools\OkrsTool;
use App\Mcp\Tools\OpenImpedimentTool;
use App\Mcp\Tools\PlanningTool;
use App\Mcp\Tools\PublishScopeTool;
use App\Mcp\Tools\ReleaseTool;
use App\Mcp\Tools\ReopenImpedimentTool;
use App\Mcp\Tools\ResolveImpedimentTool;
use App\Mcp\Tools\ScrumIndicatorsTool;
use App\Mcp\Tools\SprintHoursTool;
use App\Mcp\Tools\SprintMetricsTool;
use App\Mcp\Tools\SprintPanelTool;
use App\Mcp\Tools\SprintRetrospectiveTool;
use App\Mcp\Tools\SprintReviewTool;
use App\Mcp\Tools\TaskChecklistTool;
use App\Mcp\Tools\TaskHistoryTool;
use App\Mcp\Tools\TaskOptionsTool;
use App\Mcp\Tools\TaskTimeTool;
use App\Mcp\Tools\TeamTool;
use App\Mcp\Tools\TicketOptionsTool;
use App\Mcp\Tools\UpdateTaskTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * MCP do Yuv Sprint Metrics: as ferramentas de IA consultam, com o login da pessoa, os mesmos dados das telas que ela
 * vê no Metrics. Cada ferramenta confere o acesso à tela correspondente.
 */
#[Name('Yuv Sprint Metrics')]
#[Version('1.2.0')]
#[Instructions('Dados de gestão ágil do time de desenvolvimento da YUV (sprints, cerimônias, capacity e indicadores), vindos do Monday e das cerimônias registradas no Yuv Sprint Metrics. Responda em português do Brasil. Use os números exatamente como as ferramentas retornam e cite a sprint e o período a que se referem. Comece pela ferramenta current-account para saber quais telas a pessoa pode consultar. As ferramentas que alteram dados (create-ticket, create-task, update-task, comment-task, archive-task, move-task, generate-task, task-checklist, task-time, publish-scope e os impedimentos) gravam direto no Monday (ou nas tasks próprias do Metrics, quando ligadas) ou na Daily: mostre antes exatamente o que será feito e só chame depois que a pessoa confirmar.')]
class MetricsServer extends Server
{
    public int $defaultPaginationLength = 50;

    protected array $tools = [
        CurrentAccountTool::class,
        ControlTowerTool::class, BurndownTool::class, DashboardTool::class, SprintMetricsTool::class,
        EpicsTool::class, TeamTool::class, CardsTool::class, CardDetailsTool::class,
        PlanningTool::class, DailyActionsTool::class, DailyMetricsTool::class,
        SprintReviewTool::class, SprintRetrospectiveTool::class, OkrsTool::class,
        ScrumIndicatorsTool::class, FirefighterPanelTool::class, SprintPanelTool::class,
        CapacityTool::class, SprintHoursTool::class, ForecastTool::class, HourConsumptionTool::class, ReleaseTool::class,
        MondayCardTool::class, TaskHistoryTool::class, PublishScopeTool::class,
        BoardsTool::class, BoardItemsTool::class, BoardSummaryTool::class, ClientReportTool::class,
        TicketOptionsTool::class, CreateTicketTool::class,
        TaskOptionsTool::class, CreateTaskTool::class, UpdateTaskTool::class, CommentTaskTool::class, ArchiveTaskTool::class,
        ListTasksTool::class, MoveTaskTool::class, GenerateTaskTool::class, TaskChecklistTool::class, TaskTimeTool::class, BoardAutomationsTool::class,
        OpenImpedimentTool::class, ResolveImpedimentTool::class, ReopenImpedimentTool::class,
    ];

    protected array $resources = [
        ConsultingMethodResource::class,
    ];

    protected array $prompts = [
        ConsultingScopePrompt::class,
    ];
}
