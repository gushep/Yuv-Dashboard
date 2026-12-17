<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\LegacyMondayItems;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Página única que desenha todas as telas. Com as tasks próprias como fonte, o link antigo do card do Monday
 * (?item=ID, de e-mails e notificações) vira o link da task do Metrics (?task=ID), sem consultar o Monday.
 */
class DashboardController extends Controller
{
    /** Abas da tela Tarefas com endereço próprio: slug do caminho => nome da visão padrão (contrato de UI, AGENTS.md). */
    public const TASK_TABS = [
        'visao360' => 'Visão 360°', 'triagem' => 'Triagem', 'roadmap' => 'Roadmap', 'backlog' => 'Backlog',
        'sprint-atual' => 'Sprint atual', 'suporte' => 'Suporte',
    ];

    public function __invoke(Request $request, LegacyMondayItems $legacy): View|RedirectResponse
    {
        return $this->page($request, $legacy);
    }

    /**
     * Endereço próprio de cada aba padrão da tela Tarefas (/tarefas/sprint-atual): abre a tela com a visão padrão de
     * mesmo nome e, com ?pessoa=<e-mail>, já filtrada por essa pessoa. Mesmo acesso de /tarefas; slug fora do mapa dá 404
     * pela rota.
     */
    public function tasksTab(Request $request, LegacyMondayItems $legacy, string $tab): View|RedirectResponse
    {
        $email = trim((string) $request->query('pessoa', ''));
        $person = $email === '' ? null : User::query()->where('email', $email)->value('id');

        return $this->page($request, $legacy, ['tab' => $tab, 'view' => self::TASK_TABS[$tab], 'person' => $person === null ? null : (int) $person]);
    }

    /**
     * @param  array{tab: string, view: string, person: int|null}|null  $taskRoute  aba e pessoa pedidas na URL da tela Tarefas
     */
    private function page(Request $request, LegacyMondayItems $legacy, ?array $taskRoute = null): View|RedirectResponse
    {
        if (LegacyMondayItems::active() && $request->filled('item') && ! $request->filled('task')) {
            $path = $legacy->redirectPath($request->path(), $request->query());
            if ($path !== null) {
                return redirect($path);
            }
        }

        return view('dashboard', ['taskRoute' => $taskRoute]);
    }
}
