<?php

namespace App\Http\Controllers;

use App\Models\TaskFieldOption;
use App\TaskBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Cadastro das opções; arquivar preserva as tasks e o histórico que já usam o rótulo. */
class TaskFieldOptionSettingsController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'options' => TaskFieldOption::query()->orderBy('board')->orderBy('field')->orderBy('position')->orderBy('id')->get()->map($this->present(...)),
            'boards' => TaskBoard::options(), 'fields' => TaskFieldOption::FIELDS,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $option = TaskFieldOption::create($this->validated($request));

        return response()->json(['option' => $this->present($option)], 201);
    }

    public function update(Request $request, TaskFieldOption $option): JsonResponse
    {
        $option->update($this->validated($request, $option));

        return response()->json(['option' => $this->present($option)]);
    }

    public function archive(Request $request, TaskFieldOption $option): JsonResponse
    {
        $data = $request->validate(['archived' => ['required', 'boolean']]);
        $option->update(['archived_at' => $data['archived'] ? now() : null]);

        return response()->json(['option' => $this->present($option)]);
    }

    /** @return array<string, mixed> */
    private function present(TaskFieldOption $option): array
    {
        return ['id' => $option->id, 'field' => $option->field, 'board' => $option->board, 'label' => $option->label, 'color' => $option->color, 'position' => $option->position, 'archivedAt' => $option->archived_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?TaskFieldOption $option = null): array
    {
        return $request->validate([
            'field' => ['required', Rule::in(TaskFieldOption::FIELDS)],
            'board' => ['nullable', Rule::enum(TaskBoard::class)],
            'label' => ['required', 'string', 'max:80', Rule::unique(TaskFieldOption::class)->where('field', $request->input('field'))->where('board', $request->input('board'))->ignore($option)],
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'position' => ['required', 'integer', 'between:0,65535'],
        ], [
            'label.required' => 'Informe o rótulo.', 'label.max' => 'O rótulo deve ter no máximo 80 caracteres.',
            'label.unique' => 'Este rótulo já existe neste campo e quadro.', 'field.in' => 'Campo inválido.',
            'board.enum' => 'Quadro inválido.', 'color.regex' => 'Use uma cor hexadecimal no formato #RRGGBB.',
        ]);
    }
}
