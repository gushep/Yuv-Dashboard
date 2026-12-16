<?php

namespace App\Http\Controllers;

use App\BoardColumnType;
use App\Models\BoardColumn;
use App\Models\Task;
use App\Screen;
use App\Services\BoardColumns;
use App\Services\BoardLabels;
use App\TaskBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Gestão das colunas (Configurações e a própria tabela da tela Quadros): fixas e personalizadas formam um conjunto
 * único para todas as tasks, guardado em Tarefas (BoardColumns::CUSTOM_BOARD); o `board` da requisição é ignorado. Listar, criar, renomear, mudar
 * o tipo quando os valores se convertem, opções e cores, etiquetas na célula, duplicar, reordenar, ocultar e arquivar.
 * Alterar exige a tela Configurações ou poder editar as tasks do quadro (gate manage-board-columns). As fixas só mudam
 * nome, ordem, ocultar e as etiquetas (status, tipo, prioridade, planejada).
 */
class BoardColumnController extends Controller
{
    public function __construct(private BoardColumns $columns) {}

    public function index(Request $request): JsonResponse
    {
        $board = $this->board($request);
        if (config('metrics.tasks_source') === 'metrics' && Gate::denies('access-screen', Screen::Settings->value)) {
            Gate::authorize('viewAny', [Task::class, $board]);
        }
        $columns = $this->columns->columns($board, true)->loadCount('values');

        return response()->json([
            'board' => $board->value,
            'boards' => TaskBoard::options(),
            'types' => array_map(fn (BoardColumnType $type): array => [
                'value' => $type->value, 'label' => $type->label(), 'hasOptions' => $type->hasOptions(),
                'convertsTo' => array_values(array_map(fn (BoardColumnType $target): string => $target->value, array_filter(BoardColumnType::custom(), fn (BoardColumnType $target): bool => $target !== $type && $type->convertsTo($target)))),
            ], BoardColumnType::custom()),
            'canEdit' => Gate::allows('manage-board-columns', $board),
            'columns' => $columns->map(fn (BoardColumn $column): array => $this->columns->admin($column))->values()->all(),
        ]);
    }

    /**
     * Cria uma coluna personalizada. Ela é global (guardada em Tarefas, vale para as tasks de todos os quadros), então
     * a permissão é a de gerenciar as colunas de Tarefas, seja qual for o quadro aberto na tela.
     */
    public function store(Request $request): JsonResponse
    {
        $this->board($request);
        Gate::authorize('manage-board-columns', BoardColumns::CUSTOM_BOARD);
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in(array_column(BoardColumnType::custom(), 'value'))],
            'hidden' => ['sometimes', 'boolean'],
            ...$this->optionRules(),
        ], $this->messages());
        $column = $this->columns->create($data);

        return response()->json(['column' => $this->columns->admin($column)], 201);
    }

    public function update(Request $request, BoardColumn $boardColumn): JsonResponse
    {
        Gate::authorize('manage-board-columns', $boardColumn->board);
        $data = $request->validate([
            'label' => ['sometimes', 'string', 'max:120'],
            'type' => ['sometimes', Rule::in(array_column(BoardColumnType::custom(), 'value'))],
            'hidden' => ['sometimes', 'boolean'],
            ...$this->optionRules(),
        ], $this->messages());
        if (array_key_exists('type', $data) && $data['type'] === $boardColumn->type->value) {
            unset($data['type']);
        }
        $this->columns->update($boardColumn, $data);

        return response()->json(['column' => $this->columns->admin($boardColumn->refresh())]);
    }

    public function reorder(Request $request): JsonResponse
    {
        $board = $this->board($request);
        Gate::authorize('manage-board-columns', $board);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'distinct'],
        ], ['ids.required' => 'Informe a ordem das colunas.', 'ids.*.distinct' => 'Coluna repetida na ordem.']);
        $this->columns->reorder($board, array_map('intval', $data['ids']));

        return response()->json(['columns' => $this->columns->columns($board, true)->map(fn (BoardColumn $column): array => $this->columns->screen($column))->values()->all()]);
    }

    public function archive(Request $request, BoardColumn $boardColumn): JsonResponse
    {
        Gate::authorize('manage-board-columns', $boardColumn->board);
        $data = $request->validate(['archived' => ['required', 'boolean']]);

        return response()->json(['column' => $this->columns->admin($this->columns->archive($boardColumn, (bool) $data['archived']))]);
    }

    /**
     * Duplica a coluna (estrutura e, se pedido, os valores) como uma personalizada nova no fim do quadro.
     */
    public function duplicate(Request $request, BoardColumn $boardColumn): JsonResponse
    {
        Gate::authorize('manage-board-columns', $boardColumn->board);
        $data = $request->validate(['withValues' => ['sometimes', 'boolean']]);

        return response()->json(['column' => $this->columns->admin($this->columns->duplicate($boardColumn, (bool) ($data['withValues'] ?? false)))], 201);
    }

    /**
     * Etiquetas da coluna de status ou etiquetas, editadas na célula (BoardLabels): a lista inteira na nova ordem; `from`
     * é o rótulo anterior de uma etiqueta renomeada, para trocar também o valor gravado nas tasks do quadro.
     */
    public function labels(Request $request, BoardColumn $boardColumn, BoardLabels $labels): JsonResponse
    {
        Gate::authorize('manage-board-columns', $boardColumn->board);
        $data = $request->validate([
            'options' => ['required', 'array', 'min:1', 'max:100'],
            'options.*.label' => ['required', 'string', 'max:80', 'distinct'],
            'options.*.color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'options.*.from' => ['nullable', 'string', 'max:80', 'distinct'],
        ], [
            ...$this->messages(),
            'options.required' => 'Mantenha pelo menos uma etiqueta.',
            'options.min' => 'Mantenha pelo menos uma etiqueta.',
            'options.*.from.distinct' => 'Há etiquetas repetidas.',
        ]);

        return response()->json(['options' => $labels->apply($boardColumn, array_values($data['options']))]);
    }

    /**
     * Quadro das colunas: sempre Tarefas (BoardColumns::CUSTOM_BOARD), onde fica o conjunto único. O `board` que
     * chamadas antigas ainda mandam é conferido, mas não muda nada.
     */
    private function board(Request $request): TaskBoard
    {
        $request->validate(['board' => ['nullable', Rule::enum(TaskBoard::class)]], ['board.enum' => 'Etapa inválida.']);

        return BoardColumns::CUSTOM_BOARD;
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function optionRules(): array
    {
        return [
            'options' => ['sometimes', 'nullable', 'array', 'max:100'],
            'options.*.label' => ['required', 'string', 'max:80', 'distinct'],
            'options.*.color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'label.required' => 'Informe o nome da coluna.',
            'label.max' => 'O nome deve ter no máximo 120 caracteres.',
            'type.required' => 'Escolha o tipo da coluna.',
            'type.in' => 'Tipo de coluna inválido.',
            'options.max' => 'Use no máximo 100 opções.',
            'options.*.label.required' => 'Informe o rótulo de cada opção.',
            'options.*.label.max' => 'O rótulo da opção deve ter no máximo 80 caracteres.',
            'options.*.label.distinct' => 'Há opções repetidas.',
            'options.*.color.regex' => 'Use uma cor hexadecimal no formato #RRGGBB.',
        ];
    }
}
