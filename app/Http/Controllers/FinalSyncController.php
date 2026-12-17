<?php

namespace App\Http\Controllers;

use App\Models\FinalSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Botão "Sincronização final com o Monday" das Configurações. O pedido fica pendente e o agendador executa
 * (metrics:final-sync --pending); a tela consulta o andamento e o último resultado.
 */
class FinalSyncController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json($this->state());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['again' => ['sometimes', 'boolean']]);
        $created = DB::transaction(function () use ($data, $request): ?FinalSync {
            if (FinalSync::query()->lockForUpdate()->whereIn('status', [FinalSync::PENDING, FinalSync::RUNNING])->exists()) {
                return null;
            }
            if (empty($data['again']) && FinalSync::query()->where('status', FinalSync::SUCCEEDED)->exists()) {
                abort(response()->json(['message' => 'A sincronização final já foi concluída. Confirme "Rodar de novo" para repetir.'], 422));
            }

            return FinalSync::query()->create(['status' => FinalSync::PENDING, 'requested_by' => $request->user()->id]);
        });
        if ($created === null) {
            return response()->json(['message' => 'Já existe uma sincronização final pendente ou em andamento.', ...$this->state()], 409);
        }
        Log::info('Sincronização final com o Monday pedida.', ['user_id' => $request->user()->id, 'final_sync_id' => $created->id]);

        return response()->json($this->state(), 201);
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
     * @return array{latest: array<string, mixed>|null, lastSucceededAt: string|null, inProgress: bool}
     */
    private function state(): array
    {
        $latest = FinalSync::query()->with('requester')->latest('id')->first();

        return [
            'latest' => $latest?->present(),
            'lastSucceededAt' => FinalSync::query()->where('status', FinalSync::SUCCEEDED)->latest('finished_at')->value('finished_at')?->toIso8601String(),
            'inProgress' => FinalSync::inProgress() !== null,
        ];
    }
}
