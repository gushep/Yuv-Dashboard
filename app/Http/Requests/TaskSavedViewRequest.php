<?php

namespace App\Http\Requests;

use App\Models\TaskSavedView;
use App\Support\TaskFilter;
use App\TaskBoard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Criação e edição de uma visualização (aba) da tela Quadros. O nome é único por pessoa e quadro e, nas compartilhadas,
 * também entre as abas compartilhadas do quadro. Os filtros simples são os mesmos da tela; "config" guarda o filtro
 * avançado (App\Support\TaskFilter), as pessoas, a busca, as colunas ocultas, a ordem e as recolhidas, o agrupamento, a
 * ordenação, os grupos vazios e se a aba mostra todos os quadros juntos (allBoards, a Visão 360°).
 */
class TaskSavedViewRequest extends FormRequest
{
    /** Filtros que a visão guarda. */
    public const FILTERS = ['assignee', 'type', 'priority', 'sprint', 'epic', 'search', 'archived', 'sort', 'direction'];

    /** Partes da configuração do quadro que a visão guarda. */
    public const CONFIG = ['filter', 'people', 'search', 'hiddenColumns', 'groupBy', 'sort', 'showEmptyGroups', 'archived', 'columnOrder', 'collapsedColumns', 'allBoards'];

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
        $nameRules = [$presence, 'string', 'max:80', Rule::unique('task_saved_views', 'name')
            ->where('user_id', $view?->user_id ?? $this->user()->id)
            ->where('board', $this->targetBoard())
            ->ignore($view)];
        if ($shared) {
            $nameRules[] = Rule::unique('task_saved_views', 'name')->where('board', $this->targetBoard())->where('shared', true)->ignore($view);
        }

        return [
            'name' => $nameRules,
            'board' => [$presence, Rule::enum(TaskBoard::class)],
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
            'config' => ['sometimes', 'nullable', 'array:'.implode(',', self::CONFIG)],
            'config.filter' => ['nullable', 'array', $this->filterRule()],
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
            'config.archived' => ['nullable', 'boolean'],
            'config.columnOrder' => ['nullable', 'array', 'max:300'],
            'config.columnOrder.*' => ['string', 'max:80', 'distinct'],
            'config.collapsedColumns' => ['nullable', 'array', 'max:300'],
            'config.collapsedColumns.*' => ['string', 'max:80'],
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
            'name.unique' => 'Já existe uma visão com esse nome neste quadro.',
            'board.required' => 'Informe o quadro.',
            'board.enum' => 'Quadro inválido.',
            'mode.in' => 'Modo inválido: use Kanban ou tabela.',
            'filters.array' => 'Filtro desconhecido na visão.',
            'config.array' => 'Configuração desconhecida na visão.',
        ];
    }

    /** Filtro avançado guardado na visão: mesmas regras do filtro de /api/tasks. */
    private function filterRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $error = TaskFilter::error($value);
            if ($error !== null) {
                $fail($error);
            }
        };
    }

    /** Quadro em que a visão vai ficar: o informado, ou o atual na edição. */
    private function targetBoard(): ?string
    {
        if ($this->has('board')) {
            return (string) $this->input('board');
        }

        return $this->editedView()?->board->value;
    }

    private function editedView(): ?TaskSavedView
    {
        $view = $this->route('taskSavedView');

        return $view instanceof TaskSavedView ? $view : null;
    }
}
