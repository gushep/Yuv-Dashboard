<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Sincronização final com o Monday: trazia todos os dados uma última vez (só leitura no Monday). Está BLOQUEADA de forma
 * definitiva desde a simplificação para os 12 status (16/12/2026): reimportar do Monday traria de volta os status antigos
 * e sobrescreveria o que mudou no Metrics. Os registros ficam só como histórico das execuções feitas antes do bloqueio.
 *
 * @property int $id
 * @property int|null $requested_by
 * @property string $status
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property string|null $current_step
 * @property string|null $output
 * @property string|null $error
 * @property Carbon $created_at
 */
#[Fillable(['requested_by', 'status', 'started_at', 'finished_at', 'current_step', 'output', 'error'])]
class FinalSync extends Model
{
    public const PENDING = 'pending';

    public const RUNNING = 'running';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    /** Motivo do bloqueio, mostrado no comando, na API e no botão das Configurações. */
    public const BLOCKED_MESSAGE = 'A sincronização final com o Monday está bloqueada de forma definitiva desde a simplificação para os 12 status (16/12/2026): o Metrics é a única fonte das tasks e reimportar do Monday traria de volta os status antigos.';

    /**
     * Etapas, na ordem, com o comando e os argumentos de cada uma. A importação sem --only roda todas as etapas
     * (sprints, épicos, colunas, itens, arquivados, comentários, anexos e histórico) dos três quadros.
     *
     * @var array<string, array{label: string, command: string}>
     */
    public const STEPS = [
        'import' => ['label' => 'Importação completa dos quadros Funil, Backlog e Tarefas', 'command' => 'metrics:import-monday'],
        'field-options' => ['label' => 'Opções de status, tipo e prioridade', 'command' => 'monday:sync-field-options'],
        'assignees' => ['label' => 'Responsáveis vinculados às contas', 'command' => 'metrics:link-assignees'],
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * Recusa os pedidos que ficaram pendentes antes do bloqueio, com o motivo, para nada mais rodar a partir deles.
     *
     * @return int pedidos recusados
     */
    public static function refusePending(): int
    {
        return self::query()->where('status', self::PENDING)->update([
            'status' => self::FAILED, 'finished_at' => now(), 'current_step' => null, 'error' => self::BLOCKED_MESSAGE,
        ]);
    }

    /** Pedido ainda não concluído (pendente ou em execução). */
    public static function inProgress(): ?self
    {
        return self::query()->whereIn('status', [self::PENDING, self::RUNNING])->oldest('id')->first();
    }

    /**
     * Resumo para a tela das Configurações.
     *
     * @return array{id: int, status: string, requestedBy: string|null, requestedAt: string, startedAt: string|null, finishedAt: string|null, currentStep: string|null, output: string|null, error: string|null}
     */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'requestedBy' => $this->requester?->name,
            'requestedAt' => $this->created_at->toIso8601String(),
            'startedAt' => $this->started_at?->toIso8601String(),
            'finishedAt' => $this->finished_at?->toIso8601String(),
            'currentStep' => $this->current_step === null ? null : (self::STEPS[$this->current_step]['label'] ?? $this->current_step),
            'output' => $this->output === null ? null : mb_substr($this->output, -4000),
            'error' => $this->error,
        ];
    }
}
