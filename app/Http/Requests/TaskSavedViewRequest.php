<?php

namespace App\Http\Requests;

use App\Models\TaskSavedView;
use App\Support\TaskFilter;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Criação e edição de uma visão (aba) da lista única da tela Tarefas. O nome é único entre as visões padrão e, nas
 * pessoais, entre as da mesma pessoa. Os filtros simples são os mesmos da tela; "config" guarda o filtro avançado
 * (App\Support\TaskFilter, que também filtra pelo quadro), as pessoas, a busca, as colunas ocultas, a ordem e as
 * recolhidas, o agrupamento, a ordenação e os grupos vazios. "allBoards" fica só por compatibilidade com as visões
 * antigas: toda visão mostra a lista inteira.
 */
class TaskSavedViewRequest extends FormRequest
{
    /** Filtros que a visão guarda. */
    public const FILTERS = ['assignee', 'type', 'priority', 'sprint', 'epic', 'search', 'archived', 'sort', 'direction'];

    /** Modos do filtro de arquivadas. */
    public const ARCHIVED_MODES = ['active', 'only', 'all'];

    /** Partes da configuração da tela que a visão guarda. */
    public const CONFIG = ['filter', 'people', 'search', 'hiddenColumns', 'groupBy', 'sort', 'showEmptyGroups', 'archived', 'columnOrder', 'collapsedColumns', 'columnWidths', 'allBoards'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $view = $this->editedView();
        $presence = $view ? 'sometimes' : 'required';
        $shared = $this->has('shared') ? $this->boolean('shared') : (bool) $view?->shared;
        $unique = Rule::unique('task_saved_views', 'name')->where('shared', (int) $shared)->ignore($view);
        if (! $shared) {
            $unique->where('user_id', $view?->user_id ?? $this->user()->id);
        }

        return [
            'name' => [$presence, 'string', 'max:80', $unique],
            'shared' => ['sometimes', 'boolean'],
            'mode' => ['sometimes', Rule::in(TaskSavedView::MODES)],
            'filters' => ['sometimes', 'array:'.implode(',', self::FILTERS)],
            'filters.assignee' => ['nullable', 'integer'],
            'filters.type' => ['nullable', 'string', 'max:80'],
            'filters.priority' => ['nullable', 'string', 'max:80'],
            'filters.sprint' => ['nullable', 'integer'],
            'filters.epic' => ['nullable', 'integer'],
            'filters.search' => ['nullable', 'string', 'max:200'],
            'filters.archived' => ['nullable', 'boolean'],
            'filters.sort' => ['nullable', 'string', 'max:30'],
            'filters.direction' => ['nullable', Rule::in(['asc', 'desc'])],
            ...self::configRules(),
        ];
    }

    /**
     * Regras da configuração da tela, as mesmas para a visão e para os ajustes não salvos de cada pessoa.
     *
     * @return array<string, array<mixed>>
     */
    public static function configRules(string $presence = 'sometimes'): array
    {
        return [
            'config' => [$presence, ...($presence === 'sometimes' ? ['nullable'] : []), 'array:'.implode(',', self::CONFIG)],
            'config.filter' => ['nullable', 'array', self::filterRule()],
            'config.people' => ['nullable', 'array', 'max:100'],
            'config.people.*' => ['integer'],
            'config.search' => ['nullable', 'string', 'max:200'],
            'config.hiddenColumns' => ['nullable', 'array', 'max:200'],
            'config.hiddenColumns.*' => ['string', 'max:80'],
            'config.groupBy' => ['nullable', 'string', 'max:80'],
            'config.sort' => ['nullable', 'array:key,direction'],
            'config.sort.key' => ['nullable', 'string', 'max:80'],
            'config.sort.direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'config.showEmptyGroups' => ['nullable', 'boolean'],
            'config.archived' => ['nullable', self::archivedRule()],
            'config.columnOrder' => ['nullable', 'array', 'max:300'],
            'config.columnOrder.*' => ['string', 'max:80', 'distinct'],
            'config.collapsedColumns' => ['nullable', 'array', 'max:300'],
            'config.collapsedColumns.*' => ['string', 'max:80'],
            'config.columnWidths' => ['nullable', 'array', 'max:300'],
            'config.columnWidths.*' => ['integer', 'min:40', 'max:2000'],
            'config.allBoards' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Dê um nome para a visão.',
            'name.max' => 'O nome da visão deve ter no máximo :max caracteres.',
            'name.unique' => 'Já existe uma visão com esse nome.',
            'mode.in' => 'Modo inválido: use Kanban ou tabela.',
            'filters.array' => 'Filtro desconhecido na visão.',
            'config.array' => 'Configuração desconhecida na visão.',
        ];
    }

    /**
     * Filtro de arquivadas da visão: "active" (só as não arquivadas, o padrão), "only" (só arquivadas) ou "all". O valor
     * antigo, booleano, vale "only" (true) ou "active" (false/null).
     */
    public static function archivedMode(mixed $value): string
    {
        return match (true) {
            in_array($value, self::ARCHIVED_MODES, true) => $value,
            $value === true, $value === 1, $value === '1', $value === 'true' => 'only',
            default => 'active',
        };
    }

    /**
     * Antes de validar, o "archived" booleano da configuração (visões antigas) vira o modo correspondente.
     */
    protected function prepareForValidation(): void
    {
        $config = $this->input('config');
        if (is_array($config) && array_key_exists('archived', $config) && self::isArchivedValue($config['archived'])) {
            $this->merge(['config' => [...$config, 'archived' => self::archivedMode($config['archived'])]]);
        }
    }

    /** Aceita os três modos ou o booleano antigo. */
    private static function archivedRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! self::isArchivedValue($value)) {
                $fail('Filtro de arquivadas inválido: use active, only ou all.');
            }
        };
    }

    private static function isArchivedValue(mixed $value): bool
    {
        return in_array($value, self::ARCHIVED_MODES, true) || in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true);
    }

    /** Filtro avançado guardado na visão: mesmas regras do filtro de /api/tasks. */
    private static function filterRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $error = TaskFilter::error($value);
            if ($error !== null) {
                $fail($error);
            }
        };
    }

    private function editedView(): ?TaskSavedView
    {
        $view = $this->route('taskSavedView');

        return $view instanceof TaskSavedView ? $view : null;
    }
}
