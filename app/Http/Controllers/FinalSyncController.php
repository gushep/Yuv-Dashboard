<?php

namespace App\Http\Controllers;

use App\Models\FinalSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * Botão "Sincronização final com o Monday" das Configurações. Bloqueado de forma definitiva desde a simplificação para
 * os 12 status: o pedido é recusado e a tela mostra o motivo e o resultado da última execução feita antes do bloqueio.
 * "Recarregar opções das colunas" continua: no campo status só traz os 12 status oficiais (TaskFieldOptionSync).
 */
class FinalSyncController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json($this->state());
    }

    /**
     * Bloqueada de forma definitiva: recusa o pedido com o motivo, sem gravar nada.
     */
    public function store(Request $request): JsonResponse
    {
        Log::info('Sincronização final com o Monday recusada (bloqueada).', ['user_id' => $request->user()->id]);

        return response()->json(['message' => FinalSync::BLOCKED_MESSAGE, ...$this->state()], 423);
    }

    /**
     * Botão "Recarregar opções das colunas": traz do Monday só as colunas e as opções dos campos de seleção, na hora
     * (poucas consultas, sem cards), sem passar pelo agendador.
     */
    public function options(Request $request): JsonResponse
    {
        $code = Artisan::call('metrics:sync-options');
        Log::info('Opções das colunas recarregadas do Monday.', ['user_id' => $request->user()->id, 'exit_code' => $code]);

        return response()->json(['ok' => $code === 0, 'output' => trim(Artisan::output())], $code === 0 ? 200 : 422);
    }

    /**
     * @return array{latest: array<string, mixed>|null, lastSucceededAt: string|null, inProgress: bool, blocked: bool, blockedReason: string}
     */
    private function state(): array
    {
        $latest = FinalSync::query()->with('requester')->latest('id')->first();

        return [
            'latest' => $latest?->present(),
            'lastSucceededAt' => FinalSync::query()->where('status', FinalSync::SUCCEEDED)->latest('finished_at')->value('finished_at')?->toIso8601String(),
            'inProgress' => FinalSync::inProgress() !== null,
            'blocked' => true,
            'blockedReason' => FinalSync::BLOCKED_MESSAGE,
        ];
    }
}
