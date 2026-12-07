<?php

namespace App\Models;

use App\Support\SprintRules;
use Database\Factories\SprintFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Sprint do time, com cronograma e fechamento ("Concluído?" no Monday).
 *
 * @property Carbon|null $starts_on
 * @property Carbon|null $ends_on
 * @property Carbon|null $completed_at
 */
#[Fillable(['number', 'name', 'starts_on', 'ends_on', 'completed_at', 'monday_item_id'])]
class Sprint extends Model
{
    /** @use HasFactory<SprintFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['number' => 'integer', 'starts_on' => 'date', 'ends_on' => 'date', 'completed_at' => 'datetime'];
    }

    /**
     * @return BelongsToMany<Task, $this>
     */
    public function tasks(): BelongsToMany
    {
        return $this->belongsToMany(Task::class);
    }

    public function isCompleted(): bool
    {
        return $this->completed_at !== null;
    }

    /**
     * Sprint atual: a que contém hoje (em São Paulo) e ainda não foi encerrada.
     */
    public static function current(): ?self
    {
        $today = SprintRules::today();

        return self::query()->whereNull('completed_at')->whereDate('starts_on', '<=', $today)->whereDate('ends_on', '>=', $today)->orderBy('number')->first();
    }

    /**
     * Próxima sprint aberta depois desta, pela numeração.
     */
    public function next(): ?self
    {
        return self::query()->whereNull('completed_at')->where('number', '>', $this->number)->orderBy('number')->first();
    }

    /**
     * Sprints cujo período cruza o informado. Dividir só o dia da virada (uma termina no dia em que a outra começa)
     * não conta como cruzamento, porque é assim que o time encadeia sprints no Monday.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function overlapping(Builder $query, string $startsOn, string $endsOn): void
    {
        $query->whereDate('starts_on', '<', $endsOn)->whereDate('ends_on', '>', $startsOn);
    }
}
