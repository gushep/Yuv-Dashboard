<?php

namespace App\Models;

use App\Observers\TaskObserver;
use App\Services\BoardAutomationEngine;
use App\Services\BoardColumns;
use App\Services\RichTextSanitizer;
use App\Support\PlannedLabel;
use App\TaskBoard;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Task de qualquer quadro (Funil, Backlog ou Tarefas), com os campos do card do Monday. É a fonte própria do Metrics:
 * cada alteração vira uma linha do histórico (TaskObserver), e demand_id liga a task à demanda de origem.
 *
 * @property TaskBoard $board
 * @property Carbon|null $starts_on
 * @property Carbon|null $completed_on
 * @property Carbon|null $archived_at
 * @property array<int, array{id: string, name: string}>|null $monday_people
 */
#[Fillable(['monday_item_id', 'board', 'name', 'status', 'type', 'priority', 'planned', 'estimate_hours', 'real_hours', 'remaining_hours', 'impediment', 'module', 'production_bug', 'rework', 'new_feature', 'client', 'description', 'requirements', 'starts_on', 'completed_on', 'epic_id', 'demand_id', 'created_by', 'requester_name', 'requester_email', 'monday_people', 'position', 'archived_at'])]
#[ObservedBy(TaskObserver::class)]
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory, SoftDeletes;

    /** Campos acompanhados pelo histórico, com o nome mostrado ao time. */
    public const TRACKED = [
        'board' => 'Quadro', 'name' => 'Nome', 'status' => 'Status', 'type' => 'Tipo', 'priority' => 'Prioridade', 'planned' => 'Planejada',
        'estimate_hours' => 'Tempo estimado', 'real_hours' => 'Tempo real', 'remaining_hours' => 'Tempo restante revisado', 'impediment' => 'Impedimento', 'module' => 'Módulo', 'production_bug' => 'Bug produção', 'rework' => 'Retrabalho',
        'new_feature' => 'Nova funcionalidade', 'client' => 'Cliente', 'description' => 'Descrição', 'requirements' => 'Requisitos',
        'starts_on' => 'Data início', 'completed_on' => 'Data de conclusão', 'epic_id' => 'Épico', 'demand_id' => 'Demanda', 'archived_at' => 'Arquivada',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'board' => TaskBoard::class,
            'estimate_hours' => 'decimal:2',
            'real_hours' => 'decimal:2',
            'remaining_hours' => 'decimal:2',
            'production_bug' => 'boolean',
            'rework' => 'boolean',
            'new_feature' => 'boolean',
            'starts_on' => 'date',
            'completed_on' => 'date',
            'archived_at' => 'datetime',
            'monday_people' => 'array',
        ];
    }

    /**
     * Descrição rica: o HTML passa pelo RichTextSanitizer em toda gravação (tela, API, MCP, importação).
     *
     * @return Attribute<string|null, string|null>
     */
    protected function description(): Attribute
    {
        return Attribute::make(set: fn (?string $value): ?string => app(RichTextSanitizer::class)->clean($value));
    }

    /**
     * Requisitos: mesmo tratamento da descrição.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function requirements(): Attribute
    {
        return Attribute::make(set: fn (?string $value): ?string => app(RichTextSanitizer::class)->clean($value));
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    /**
     * @param  array<string, string>  $linkedNames  nomes atuais por ID do Monday, quando a leitura for operacional
     * @return list<string>
     */
    public function historicalAssigneeNames(array $linkedNames = []): array
    {
        $people = $this->monday_item_id ? ($this->monday_people ?? []) : [];

        return collect($people)->map(fn (array $person): string => $linkedNames[$person['id']] ?? $person['name'] ?? '')
            ->filter(fn (string $name): bool => filled($name))->unique()->values()->all();
    }

    /**
     * @return BelongsToMany<Sprint, $this>
     */
    public function sprints(): BelongsToMany
    {
        return $this->belongsToMany(Sprint::class);
    }

    /**
     * @return BelongsTo<Epic, $this>
     */
    public function epic(): BelongsTo
    {
        return $this->belongsTo(Epic::class);
    }

    /**
     * Demanda de origem (o card do Funil ou do Backlog que virou esta task).
     *
     * @return BelongsTo<Task, $this>
     */
    public function demand(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'demand_id');
    }

    /**
     * Tasks que nasceram desta demanda.
     *
     * @return HasMany<Task, $this>
     */
    public function derived(): HasMany
    {
        return $this->hasMany(Task::class, 'demand_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<TaskEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(TaskEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    /**
     * @return HasMany<TaskComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(TaskComment::class)->orderBy('created_at')->orderBy('id');
    }

    /**
     * @return HasMany<TaskAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(TaskAttachment::class);
    }

    /**
     * @return HasMany<TaskChecklistItem, $this>
     */
    public function checklistItems(): HasMany
    {
        return $this->hasMany(TaskChecklistItem::class)->orderBy('position')->orderBy('id');
    }

    /**
     * Valores das colunas personalizadas dos quadros (BoardColumns).
     *
     * @return HasMany<TaskCustomValue, $this>
     */
    public function customValues(): HasMany
    {
        return $this->hasMany(TaskCustomValue::class);
    }

    /**
     * Filtra pelo valor de uma coluna personalizada (`<key>` ou `custom:<key>`). Operadores em BoardColumns::OPERATORS:
     * eq, neq, contains, not_contains, empty, not_empty, gt, gte, lt, lte, in, not_in. Ex.:
     * Task::query()->whereCustom('origem', 'eq', 'Cliente') ou ->whereCustom('custom:mrr', 'in', ['Até R$1K']).
     *
     * @param  Builder<Task>  $query
     */
    public function scopeWhereCustom(Builder $query, string $key, string $operator, mixed $value = null): void
    {
        app(BoardColumns::class)->filter($query, $key, $operator, $value);
    }

    /**
     * Lançamentos do rastreamento de tempo (cronômetros e lançamentos manuais).
     *
     * @return HasMany<TaskTimeEntry, $this>
     */
    public function timeEntries(): HasMany
    {
        return $this->hasMany(TaskTimeEntry::class);
    }

    /**
     * Cronômetros rodando nesta task (no máximo um por pessoa).
     *
     * @return HasMany<TaskTimeEntry, $this>
     */
    public function runningTimeEntries(): HasMany
    {
        return $this->hasMany(TaskTimeEntry::class)->whereNull('stopped_at');
    }

    /**
     * Troca os responsáveis e registra a mudança no histórico.
     * Serializa com AssigneeBackfill pelo lock da task. A leitura bloqueante do pivô e as diferenças explícitas
     * evitam que o sync releia um snapshot antigo dentro de uma transação já aberta.
     *
     * @param  list<int>  $userIds
     */
    public function syncAssignees(array $userIds, ?User $actor = null): void
    {
        $this->getConnection()->transaction(function () use ($userIds, $actor): void {
            $task = $this->newQuery()->withTrashed()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            $before = $task->assignees()->newPivotQuery()->orderBy('user_id')->lockForUpdate()
                ->pluck('user_id')->map(fn ($id): int => (int) $id)->all();
            $after = collect($userIds)->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
            $removed = array_values(array_diff($before, $after));
            $added = array_values(array_diff($after, $before));
            if ($removed !== []) {
                $task->assignees()->detach($removed);
            }
            if ($added !== []) {
                $task->assignees()->attach($added);
            }
            if ($before !== $after) {
                $task->recordEvent('assignees', $before, $after, $actor);
            }
        });
    }

    /**
     * Troca as sprints e registra a mudança no histórico.
     *
     * @param  list<int>  $sprintIds
     */
    public function syncSprints(array $sprintIds, ?User $actor = null): void
    {
        $before = $this->sprints()->pluck('sprints.id')->sort()->values()->all();
        $this->sprints()->sync($sprintIds);
        $after = collect($sprintIds)->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
        if ($before !== $after) {
            $this->recordEvent('sprints', $before, $after, $actor);
        }
        $this->fillPlannedForSprint();
    }

    /**
     * Task com sprint não fica com a Planejada vazia: sem valor, entra como "Não Planejado". Quem vem da planning
     * ("Planejar na sprint") já chega com "Planejada" (TaskFlow::plan), e o valor preenchido nunca é trocado aqui.
     */
    public function fillPlannedForSprint(): void
    {
        if (filled($this->planned) || ! $this->sprints()->exists()) {
            return;
        }
        $label = PlannedLabel::unplanned($this->board);
        if ($label !== null) {
            $this->update(['planned' => $label]);
        }
    }

    /**
     * Grava uma linha do histórico. O que uma automação do quadro grava enquanto executa as ações sai com a origem
     * "automation" no lugar de "metrics".
     */
    public function recordEvent(string $field, mixed $from, mixed $to, ?User $actor = null, string $source = 'metrics', ?Carbon $at = null): TaskEvent
    {
        $actor ??= auth()->user() instanceof User ? auth()->user() : null;
        if ($source === 'metrics' && BoardAutomationEngine::acting()) {
            $source = TaskObserver::AUTOMATION_SOURCE;
        }

        return $this->events()->create([
            'user_id' => $actor?->getKey(),
            'field' => $field,
            'from_value' => $from,
            'to_value' => $to,
            'source' => $source,
            'occurred_at' => $at ?? now(),
        ]);
    }
}
