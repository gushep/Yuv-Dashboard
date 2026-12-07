<?php

namespace App\Http\Controllers;

use App\Models\BoardFieldMapping;
use App\Models\TaskFieldOption;
use App\Services\TaskBoardMover;
use App\TaskBoard;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Mapeamentos salvos entre as opções de dois quadros (Configurações > Mapeamento entre quadros), aplicados
 * automaticamente na prévia e ao mover tasks. O valor de destino precisa existir nas opções do quadro de destino; vazio
 * limpa o campo.
 */
class BoardFieldMappingSettingsController extends Controller
{
    public function __construct(private TaskBoardMover $mover) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'mappings' => BoardFieldMapping::query()->orderBy('from_board')->orderBy('to_board')->orderBy('field')->orderBy('from_value')->get()->map($this->present(...)),
            'boards' => TaskBoard::options(),
            'fields' => TaskFieldOption::FIELDS,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $mapping = BoardFieldMapping::create($this->validated($request));

        return response()->json(['mapping' => $this->present($mapping)], 201);
    }

    public function update(Request $request, BoardFieldMapping $mapping): JsonResponse
    {
        $mapping->update($this->validated($request, $mapping));

        return response()->json(['mapping' => $this->present($mapping)]);
    }

    public function destroy(BoardFieldMapping $mapping): JsonResponse
    {
        $mapping->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * @return array{id: int, fromBoard: string, toBoard: string, field: string, fromValue: string, toValue: ?string}
     */
    private function present(BoardFieldMapping $mapping): array
    {
        return [
            'id' => $mapping->id,
            'fromBoard' => $mapping->from_board->value,
            'toBoard' => $mapping->to_board->value,
            'field' => $mapping->field,
            'fromValue' => $mapping->from_value,
            'toValue' => $mapping->to_value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?BoardFieldMapping $mapping = null): array
    {
        $data = $request->validate([
            'from_board' => ['required', Rule::enum(TaskBoard::class)],
            'to_board' => ['required', Rule::enum(TaskBoard::class), 'different:from_board'],
            'field' => ['required', 'string', 'max:120', function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                if (! is_string($value) || ! $this->mover->mappable($value, TaskBoard::tryFrom((string) $request->input('from_board')))) {
                    $fail('Campo inválido.');
                }
            }],
            'from_value' => ['required', 'string', 'max:80', Rule::unique(BoardFieldMapping::class)
                ->where('from_board', $request->input('from_board'))->where('to_board', $request->input('to_board'))
                ->where('field', $request->input('field'))->ignore($mapping)],
            'to_value' => ['nullable', 'string', 'max:80'],
        ], [
            'from_board.required' => 'Escolha o quadro de origem.', 'to_board.required' => 'Escolha o quadro de destino.',
            'from_board.enum' => 'Quadro inválido.', 'to_board.enum' => 'Quadro inválido.',
            'to_board.different' => 'Escolha quadros diferentes.',
            'from_value.required' => 'Informe o valor na origem.', 'from_value.unique' => 'Este valor já tem mapeamento para este par de quadros.',
            'from_value.max' => 'O valor deve ter no máximo 80 caracteres.', 'to_value.max' => 'O valor deve ter no máximo 80 caracteres.',
        ]);
        validator($data)->after(function (Validator $validator) use ($data): void {
            $board = TaskBoard::from($data['to_board']);
            if (filled($data['to_value'] ?? null) && ! $this->mover->allowsTarget($data['field'], $board, $data['to_value'], TaskBoard::from($data['from_board']))) {
                $validator->errors()->add('to_value', "\"{$data['to_value']}\" não existe nas opções de {$board->label()}.");
            }
        })->validate();

        return [...$data, 'to_value' => filled($data['to_value'] ?? null) ? $data['to_value'] : null];
    }
}
