<?php

namespace App\Http\Controllers;

use App\Models\MondayConnection;
use App\Models\Task;
use App\Services\CardAttachments;
use App\Services\FeatureRequestService;
use App\Services\TaskIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Botão Novo Ticket, opção Melhoria / Feature: abre demandas no Funil de Demandas (quadro do Roadmap) do Monday ou, com
 * `metrics.tasks_source` = "metrics", no Funil do próprio Metrics (TaskIntake).
 */
class FeatureRequestController extends Controller
{
    /** Demandas abertas nesta sessão que ainda podem receber as evidências. */
    private const OPENED_REQUESTS = 'opened-feature-requests';

    public function options(Request $request, FeatureRequestService $requests, TaskIntake $intake): JsonResponse
    {
        return $this->attempt(fn (): array => [
            ...(TaskIntake::usesMetrics() ? $intake->demandOptions() : $requests->options($this->connection())),
            'requester' => $request->user()->name,
            'maxUploadBytes' => (int) min(UploadedFile::getMaxFilesize(), 50 * 1024 * 1024),
        ]);
    }

    public function store(Request $request, FeatureRequestService $requests, TaskIntake $intake): JsonResponse
    {
        $long = ['required', 'string', 'max:2000'];
        $optionalLong = ['nullable', 'string', 'max:2000'];
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'requester' => ['required', 'string', 'max:255'],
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
            'requester.required' => 'Informe o nome do solicitante.',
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

        return $this->attempt(function () use ($requests, $intake, $data, $request): array {
            $trimmed = array_map(fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $data);
            $fields = [
                ...$trimmed,
                'solution' => $trimmed['solution'] ?? '', 'requirements' => $trimmed['requirements'] ?? '', 'mrr' => $trimmed['mrr'] ?? '',
                'affected' => array_values(array_unique($data['affected'])),
            ];
            if (TaskIntake::usesMetrics()) {
                $task = $intake->createDemand($fields, $request->user());
                $request->session()->push(self::OPENED_REQUESTS, self::metricsKey($task->id));

                return ['saved' => true, 'id' => (string) $task->id, 'taskId' => $task->id, 'url' => '', 'boardName' => $task->board->label(), 'source' => TaskIntake::SOURCE_METRICS];
            }
            $created = $requests->create($this->connection(), $fields);
            Log::info('Demanda aberta pelo dashboard.', ['item' => $created['id'], 'user' => $request->user()->email]);
            $request->session()->push(self::OPENED_REQUESTS, $created['id']);

            return ['saved' => true, ...$created];
        });
    }

    /**
     * Evidência da demanda, guardada no bucket. Só vale para demandas abertas pelo próprio usuário nesta sessão.
     */
    public function attachFile(Request $request, string $item, CardAttachments $attachments, TaskIntake $intake): JsonResponse
    {
        $metrics = TaskIntake::usesMetrics();
        abort_unless(in_array($metrics ? self::metricsKey($item) : $item, $request->session()->get(self::OPENED_REQUESTS, []), true), 403);
        $request->validate(['file' => ['required', 'file', 'max:51200']], [
            'file.required' => 'Selecione um arquivo.',
            'file.file' => 'O servidor não recebeu o arquivo; ele pode ser maior que o limite de upload configurado no PHP.',
            'file.uploaded' => 'O servidor não recebeu o arquivo; ele pode ser maior que o limite de upload configurado no PHP.',
            'file.max' => 'Cada arquivo deve ter no máximo 50 MB.',
        ]);

        return $this->attempt(function () use ($request, $attachments, $intake, $item, $metrics): array {
            if ($metrics) {
                $intake->attach(Task::query()->findOrFail((int) $item), $request->file('file'), $request->user());
            } else {
                $attachments->store($request->file('file'), $item, null, $request->user());
            }

            return ['saved' => true];
        });
    }

    /**
     * Chave na sessão da demanda aberta no Metrics, separada dos ids de card do Monday.
     */
    private static function metricsKey(int|string $taskId): string
    {
        return "metrics:{$taskId}";
    }

    private function connection(): MondayConnection
    {
        $connection = MondayConnection::current();
        if (blank($connection->token)) {
            throw new RuntimeException('Integração com o Monday não configurada.');
        }

        return $connection;
    }

    private function attempt(callable $callback): JsonResponse
    {
        try {
            return response()->json($callback());
        } catch (RuntimeException $exception) {
            return response()->json(['error' => $exception->getMessage()], 422);
        }
    }
}
