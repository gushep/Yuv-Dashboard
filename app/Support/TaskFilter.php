<?php

namespace App\Support;

use App\Models\Sprint;
use App\Models\Task;
use Illuminate\Database\Eloquent\Builder;

/**
 * Filtro avançado da tela Quadros, no formato do Monday: "Onde <coluna> <operador> <valor>", várias condições ligadas
 * por E/OU e grupos de condições (um nível). Formato:
 * {conjunction: "and"|"or", rules: [{column, operator, value?} | {conjunction, rules: [{column, operator, value?}]}]}.
 * As colunas usam as mesmas chaves do JSON das tasks (public/board-columns.js). Colunas personalizadas `custom:<key>`
 * valem quando a Task tiver o escopo whereCustom. O filtro é aplicado no banco, então funciona com qualquer volume.
 */
final class TaskFilter
{
    /** Condições somadas em todo o filtro (inclusive dentro dos grupos). */
    public const MAX_RULES = 40;

    /** Colunas filtráveis: tipo e, quando há, a coluna do banco ou a relação. */
    public const COLUMNS = [
        'name' => ['type' => 'text', 'column' => 'name'],
        'client' => ['type' => 'text', 'column' => 'client'],
        'module' => ['type' => 'text', 'column' => 'module'],
        'impediment' => ['type' => 'text', 'column' => 'impediment'],
        'status' => ['type' => 'option', 'column' => 'status'],
        'type' => ['type' => 'option', 'column' => 'type'],
        'priority' => ['type' => 'option', 'column' => 'priority'],
        'planned' => ['type' => 'option', 'column' => 'planned'],
        'board' => ['type' => 'option', 'column' => 'board'],
        'assignees' => ['type' => 'people', 'relation' => 'assignees'],
        'sprints' => ['type' => 'people', 'relation' => 'sprints'],
        'epic' => ['type' => 'people', 'column' => 'epic_id'],
        'createdBy' => ['type' => 'people', 'column' => 'created_by'],
        'estimateHours' => ['type' => 'number', 'column' => 'estimate_hours'],
        'realHours' => ['type' => 'number', 'column' => 'real_hours'],
        'remainingHours' => ['type' => 'number', 'column' => 'remaining_hours'],
        'id' => ['type' => 'number', 'column' => 'id'],
        'startsOn' => ['type' => 'date', 'column' => 'starts_on'],
        'completedOn' => ['type' => 'date', 'column' => 'completed_on'],
        'createdAt' => ['type' => 'date', 'column' => 'created_at'],
        'updatedAt' => ['type' => 'date', 'column' => 'updated_at'],
        'productionBug' => ['type' => 'checkbox', 'column' => 'production_bug'],
        'rework' => ['type' => 'checkbox', 'column' => 'rework'],
        'newFeature' => ['type' => 'checkbox', 'column' => 'new_feature'],
    ];

    /** Operadores aceitos por tipo de coluna. */
    public const OPERATORS = [
        'text' => ['contains', 'not_contains', 'is', 'is_not', 'empty', 'not_empty'],
        'option' => ['is', 'is_not', 'empty', 'not_empty'],
        'people' => ['is', 'is_not', 'empty', 'not_empty'],
        'number' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'empty', 'not_empty'],
        'date' => ['is', 'before', 'after', 'empty', 'not_empty'],
        'checkbox' => ['checked', 'unchecked'],
    ];

    /** Operadores que não pedem valor. */
    public const WITHOUT_VALUE = ['empty', 'not_empty', 'checked', 'unchecked'];

    private const COMPARISONS = ['eq' => '=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];

    /**
     * Confere o filtro inteiro. Devolve a primeira mensagem de erro, ou null se estiver válido.
     */
    public static function error(mixed $filter): ?string
    {
        if (! is_array($filter) || ! isset($filter['rules']) || ! is_array($filter['rules']) || ! array_is_list($filter['rules'])) {
            return 'Filtro em formato inválido.';
        }
        $count = 0;

        return self::groupError($filter, true, $count) ?? ($count > self::MAX_RULES ? 'Use no máximo '.self::MAX_RULES.' condições no filtro.' : null);
    }

    /**
     * Aplica um filtro já validado à consulta das tasks.
     *
     * @param  array{conjunction?: string, rules: list<array<string, mixed>>}  $filter
     */
    public static function apply(Builder $query, array $filter, ?int $userId = null): Builder
    {
        return $query->where(fn (Builder $nested) => self::applyGroup($nested, $filter, $userId));
    }

    /**
     * @param  array<string, mixed>  $group
     */
    private static function groupError(array $group, bool $root, int &$count): ?string
    {
        if (isset($group['conjunction']) && ! in_array($group['conjunction'], ['and', 'or'], true)) {
            return 'Use "e" ou "ou" para ligar as condições.';
        }
        if (! is_array($group['rules'] ?? null) || ! array_is_list($group['rules'])) {
            return 'Grupo de filtros em formato inválido.';
        }
        foreach ($group['rules'] as $rule) {
            if (! is_array($rule)) {
                return 'Condição do filtro em formato inválido.';
            }
            if (array_key_exists('rules', $rule)) {
                if (! $root) {
                    return 'Grupos de filtros não podem ficar dentro de outro grupo.';
                }
                $error = self::groupError($rule, false, $count);
            } else {
                $count++;
                $error = self::ruleError($rule);
            }
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private static function ruleError(array $rule): ?string
    {
        $column = $rule['column'] ?? null;
        $operator = $rule['operator'] ?? null;
        if (! is_string($column) || ! is_string($operator)) {
            return 'Escolha a coluna e a condição do filtro.';
        }
        if (self::isCustom($column)) {
            if (! self::supportsCustom()) {
                return "Coluna desconhecida no filtro: {$column}.";
            }

            return in_array($operator, array_unique(array_merge(...array_values(self::OPERATORS))), true) ? null : "Condição desconhecida no filtro: {$operator}.";
        }
        $type = self::COLUMNS[$column]['type'] ?? null;
        if ($type === null) {
            return "Coluna desconhecida no filtro: {$column}.";
        }
        if (! in_array($operator, self::OPERATORS[$type], true)) {
            return "A condição \"{$operator}\" não vale para a coluna {$column}.";
        }
        if (in_array($operator, self::WITHOUT_VALUE, true)) {
            return null;
        }

        return self::valueError($column, $type, $rule['value'] ?? null);
    }

    private static function valueError(string $column, string $type, mixed $value): ?string
    {
        $missing = "Informe o valor do filtro de {$column}.";

        return match ($type) {
            'text' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 200 ? null : $missing,
            'number' => is_numeric($value) ? null : "O filtro de {$column} precisa de um número.",
            'date' => is_string($value) && self::isDate($value) ? null : "O filtro de {$column} precisa de uma data (AAAA-MM-DD).",
            'option' => self::listError(self::values($value), fn (mixed $item): bool => is_string($item) && mb_strlen($item) <= 200, $missing),
            'people' => self::listError(self::values($value), fn (mixed $item): bool => is_int($item) || (is_string($item) && ctype_digit($item))
                || ($item === 'me' && in_array($column, ['assignees', 'createdBy'], true)) || ($item === 'current' && $column === 'sprints'), $missing),
            default => null,
        };
    }

    /**
     * @param  list<mixed>  $values
     */
    private static function listError(array $values, callable $valid, string $message): ?string
    {
        return $values !== [] && count($values) <= 100 && collect($values)->every($valid) ? null : $message;
    }

    /**
     * @return list<mixed>
     */
    private static function values(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        return is_array($value) ? array_values($value) : [$value];
    }

    private static function isDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private static function isCustom(string $column): bool
    {
        return str_starts_with($column, 'custom:') && strlen($column) > 7;
    }

    /** Colunas personalizadas usam o escopo Task::whereCustom (BoardColumns::filter). */
    private static function supportsCustom(): bool
    {
        return method_exists(Task::class, 'scopeWhereCustom');
    }

    /**
     * Operador e valor do filtro da tela no formato de BoardColumns::filter: is/is_not viram in/not_in (lista de
     * valores), before/after viram lt/gt, checked/unchecked viram not_empty/empty.
     *
     * @return array{0: string, 1: mixed}
     */
    private static function customOperator(string $operator, mixed $value): array
    {
        return match ($operator) {
            'is' => ['in', self::values($value)],
            'is_not' => ['not_in', self::values($value)],
            'before' => ['lt', $value],
            'after' => ['gt', $value],
            'checked' => ['not_empty', null],
            'unchecked' => ['empty', null],
            default => [$operator, $value],
        };
    }

    /**
     * @param  array<string, mixed>  $group
     */
    private static function applyGroup(Builder $query, array $group, ?int $userId): void
    {
        $method = ($group['conjunction'] ?? 'and') === 'or' ? 'orWhere' : 'where';
        foreach ($group['rules'] as $rule) {
            $query->{$method}(function (Builder $nested) use ($rule, $userId): void {
                if (array_key_exists('rules', $rule)) {
                    self::applyGroup($nested, $rule, $userId);
                } else {
                    self::applyRule($nested, $rule, $userId);
                }
            });
        }
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private static function applyRule(Builder $query, array $rule, ?int $userId): void
    {
        $column = $rule['column'];
        $operator = $rule['operator'];
        $value = $rule['value'] ?? null;
        if (self::isCustom($column)) {
            [$customOperator, $customValue] = self::customOperator($operator, $value);
            $query->whereCustom(substr($column, 7), $customOperator, $customValue);

            return;
        }
        $definition = self::COLUMNS[$column];
        $field = isset($definition['column']) ? $query->qualifyColumn($definition['column']) : null;

        match ($definition['type']) {
            'text' => self::text($query, $field, $operator, (string) $value),
            'option' => self::option($query, $field, $operator, array_map('strval', self::values($value))),
            'people' => self::people($query, $definition, $field, $operator, self::ids($column, self::values($value), $userId)),
            'number' => self::number($query, $field, $operator, $value),
            'date' => self::date($query, $field, $operator, (string) $value),
            'checkbox' => $operator === 'checked'
                ? $query->where($field, true)
                : $query->where(fn (Builder $q) => $q->where($field, false)->orWhereNull($field)),
        };
    }

    private static function text(Builder $query, string $field, string $operator, string $value): void
    {
        $like = '%'.addcslashes($value, '%_\\').'%';
        match ($operator) {
            'contains' => $query->where($field, 'like', $like),
            'not_contains' => $query->where(fn (Builder $q) => $q->whereNull($field)->orWhere($field, 'not like', $like)),
            'is' => $query->where($field, $value),
            'is_not' => $query->where(fn (Builder $q) => $q->whereNull($field)->orWhere($field, '!=', $value)),
            'empty' => $query->where(fn (Builder $q) => $q->whereNull($field)->orWhere($field, '')),
            'not_empty' => $query->whereNotNull($field)->where($field, '!=', ''),
        };
    }

    /**
     * @param  list<string>  $values
     */
    private static function option(Builder $query, string $field, string $operator, array $values): void
    {
        match ($operator) {
            'is' => $query->whereIn($field, $values),
            'is_not' => $query->where(fn (Builder $q) => $q->whereNull($field)->orWhereNotIn($field, $values)),
            'empty' => $query->where(fn (Builder $q) => $q->whereNull($field)->orWhere($field, '')),
            'not_empty' => $query->whereNotNull($field)->where($field, '!=', ''),
        };
    }

    /**
     * @param  array{type: string, column?: string, relation?: string}  $definition
     * @param  list<int>  $ids
     */
    private static function people(Builder $query, array $definition, ?string $field, string $operator, array $ids): void
    {
        if (isset($definition['relation'])) {
            $relation = $definition['relation'];
            $inIds = fn (Builder $q) => $q->whereIn($q->qualifyColumn('id'), $ids);
            match ($operator) {
                'is' => $query->whereHas($relation, $inIds),
                'is_not' => $query->whereDoesntHave($relation, $inIds),
                'empty' => $query->doesntHave($relation),
                'not_empty' => $query->has($relation),
            };

            return;
        }
        match ($operator) {
            'is' => $query->whereIn($field, $ids),
            'is_not' => $query->where(fn (Builder $q) => $q->whereNull($field)->orWhereNotIn($field, $ids)),
            'empty' => $query->whereNull($field),
            'not_empty' => $query->whereNotNull($field),
        };
    }

    /**
     * Ids do filtro de pessoas, sprints ou épicos: "me" é a pessoa logada e "current" a sprint atual (sem sprint atual,
     * nenhuma task casa).
     *
     * @param  list<mixed>  $values
     * @return list<int>
     */
    private static function ids(string $column, array $values, ?int $userId): array
    {
        return array_values(array_map(fn (mixed $value): int => match (true) {
            $value === 'me' => $userId ?? 0,
            $value === 'current' && $column === 'sprints' => Sprint::current()?->id ?? 0,
            default => (int) $value,
        }, $values));
    }

    private static function number(Builder $query, string $field, string $operator, mixed $value): void
    {
        match ($operator) {
            'empty' => $query->whereNull($field),
            'not_empty' => $query->whereNotNull($field),
            'neq' => $query->where(fn (Builder $q) => $q->whereNull($field)->orWhere($field, '!=', $value + 0)),
            default => $query->where($field, self::COMPARISONS[$operator], $value + 0),
        };
    }

    private static function date(Builder $query, string $field, string $operator, string $value): void
    {
        match ($operator) {
            'empty' => $query->whereNull($field),
            'not_empty' => $query->whereNotNull($field),
            'is' => $query->whereDate($field, '=', $value),
            'before' => $query->whereDate($field, '<', $value),
            'after' => $query->whereDate($field, '>', $value),
        };
    }
}
