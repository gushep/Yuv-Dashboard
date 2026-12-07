<?php

namespace App\Http\Requests;

use App\Models\BoardAutomation;
use App\Models\TaskFieldOption;
use App\Support\BoardAutomationCatalog;
use App\TaskBoard;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Criação e edição de uma automação do quadro. O quadro só é escolhido na criação; na edição vale mandar só uma parte
 * (ex.: ligar/desligar). Gatilho, condições e ações seguem o BoardAutomationCatalog, e os valores são conferidos no
 * tipo de cada campo e nas opções do quadro (status, tipo, prioridade, planejada).
 */
class BoardAutomationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $presence = $this->editedAutomation() ? 'sometimes' : 'required';
        $fields = array_keys(BoardAutomationCatalog::FIELDS);

        return [
            'board' => [$this->editedAutomation() ? 'prohibited' : 'required', Rule::enum(TaskBoard::class)],
            'name' => [$presence, 'string', 'max:120'],
            'enabled' => ['sometimes', 'boolean'],
            'trigger' => [$presence, 'array'],
            'trigger.type' => ['required_with:trigger', Rule::in(array_keys(BoardAutomationCatalog::TRIGGERS))],
            'trigger.field' => ['nullable', 'required_if:trigger.type,field_changed,date_arrives', Rule::in($fields)],
            'trigger.from' => ['nullable'],
            'trigger.to' => ['nullable'],
            'trigger.on_create' => ['sometimes', 'boolean'],
            'trigger.user_id' => ['nullable', 'integer', 'exists:users,id'],
            'conditions' => [$this->editedAutomation() ? 'sometimes' : 'present', 'array', 'max:10'],
            'conditions.*.field' => ['required', Rule::in($fields)],
            'conditions.*.operator' => ['required', Rule::in(array_keys(BoardAutomationCatalog::OPERATORS))],
            'conditions.*.value' => ['nullable'],
            'actions' => [$presence, 'array', 'min:1', 'max:10'],
            'actions.*.type' => ['required', Rule::in(array_keys(BoardAutomationCatalog::ACTIONS))],
            'actions.*.field' => ['nullable', Rule::in($fields)],
            'actions.*.value' => ['nullable'],
            'actions.*.users' => ['nullable', 'array', 'max:50'],
            'actions.*.users.*' => ['integer', 'exists:users,id'],
            'actions.*.actor' => ['sometimes', 'boolean'],
            'actions.*.assignees' => ['sometimes', 'boolean'],
            'actions.*.all' => ['sometimes', 'boolean'],
            'actions.*.board' => ['nullable', Rule::enum(TaskBoard::class)],
            'actions.*.status' => ['nullable', 'string', 'max:80'],
            'actions.*.message' => ['nullable', 'string', 'max:500'],
            'actions.*.text' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'board.required' => 'Informe o quadro da automação.',
            'board.prohibited' => 'O quadro da automação não muda: duplique a regra no outro quadro.',
            'name.required' => 'Dê um nome para a automação.',
            'name.max' => 'O nome deve ter no máximo :max caracteres.',
            'trigger.required' => 'Escolha quando a automação roda.',
            'trigger.type.in' => 'Gatilho desconhecido.',
            'trigger.field.required_if' => 'Escolha o campo do gatilho.',
            'conditions.max' => 'Use no máximo :max condições.',
            'actions.required' => 'Escolha ao menos uma ação.',
            'actions.min' => 'Escolha ao menos uma ação.',
            'actions.max' => 'Use no máximo :max ações.',
            'actions.*.type.in' => 'Ação desconhecida.',
            'actions.*.users.*.exists' => 'Pessoa não encontrada.',
        ];
    }

    /**
     * Confere o que depende do tipo: valores de cada campo, quadro de destino e as pessoas das ações.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $board = $this->board();
            $trigger = $this->input('trigger');
            if (is_array($trigger)) {
                $this->checkTrigger($validator, $trigger, $board);
            }
            foreach ((array) $this->input('conditions', []) as $index => $condition) {
                if (! in_array($condition['operator'], BoardAutomationCatalog::UNARY_OPERATORS, true) && ! filled($condition['value'] ?? null) && ($condition['value'] ?? null) !== false) {
                    $validator->errors()->add("conditions.{$index}.value", 'Informe o valor da condição.');
                }
            }
            foreach ((array) $this->input('actions', []) as $index => $action) {
                foreach ($this->actionErrors($action, $board) as $message) {
                    $validator->errors()->add("actions.{$index}", $message);
                }
            }
        }];
    }

    /**
     * Dados prontos para gravar: só as chaves que cada gatilho, condição e ação usam, já no tipo certo.
     *
     * @return array<string, mixed>
     */
    public function automation(): array
    {
        $data = $this->safe()->only(['board', 'name', 'enabled']);
        if ($this->has('trigger')) {
            $data['trigger'] = $this->cleanTrigger((array) $this->input('trigger'));
        }
        if ($this->has('conditions')) {
            $data['conditions'] = array_map(fn (array $condition): array => in_array($condition['operator'], BoardAutomationCatalog::UNARY_OPERATORS, true)
                ? ['field' => $condition['field'], 'operator' => $condition['operator']]
                : ['field' => $condition['field'], 'operator' => $condition['operator'], 'value' => $this->cleanValue($condition['field'], $condition['value'] ?? null)],
                array_values((array) $this->input('conditions')));
        }
        if ($this->has('actions')) {
            $data['actions'] = array_map(fn (array $action): array => $this->cleanAction($action), array_values((array) $this->input('actions')));
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $trigger
     */
    private function checkTrigger(Validator $validator, array $trigger, TaskBoard $board): void
    {
        $type = $trigger['type'];
        if ($type === 'date_arrives' && ! in_array($trigger['field'], BoardAutomationCatalog::fieldsOfType('date'), true)) {
            $validator->errors()->add('trigger.field', 'Escolha um campo de data.');
        }
        if ($type === 'status_changed') {
            $statuses = $this->statusList($trigger['to'] ?? []);
            if ($statuses === []) {
                $validator->errors()->add('trigger.to', 'Escolha o status do gatilho.');
            }
            foreach ($statuses as $status) {
                if (! TaskFieldOption::allows('status', $board, $status)) {
                    $validator->errors()->add('trigger.to', "O status \"{$status}\" não existe no quadro {$board->label()}.");
                }
            }
        }
        if ($type === 'field_changed') {
            foreach (['from', 'to'] as $key) {
                $value = $trigger[$key] ?? null;
                if (filled($value) && ($message = $this->valueError((string) $trigger['field'], $value, $board)) !== null) {
                    $validator->errors()->add("trigger.{$key}", $message);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $action
     * @return list<string>
     */
    private function actionErrors(array $action, TaskBoard $board): array
    {
        $field = $action['field'] ?? null;

        return array_values(array_filter(match ($action['type']) {
            'set_field' => [$field === null ? 'Escolha o campo.' : $this->valueError($field, $action['value'] ?? null, $board, true)],
            'clear_field' => [$field === null ? 'Escolha o campo.' : (in_array($field, BoardAutomationCatalog::REQUIRED_FIELDS, true) ? 'O nome da task não pode ficar vazio.' : null)],
            'assign', 'unassign' => [($action['users'] ?? []) === [] && ! ($action['actor'] ?? false) && ! ($action['all'] ?? false) ? 'Escolha quem atribuir ou remover.' : null],
            'move_board', 'derive' => $this->targetErrors($action, $board),
            'notify' => [($action['users'] ?? []) === [] && ! ($action['actor'] ?? false) && ! ($action['assignees'] ?? false) ? 'Escolha quem notificar.' : null],
            'comment' => [blank($action['text'] ?? null) ? 'Escreva o comentário.' : null],
            default => [],
        }));
    }

    /**
     * @param  array<string, mixed>  $action
     * @return list<string|null>
     */
    private function targetErrors(array $action, TaskBoard $board): array
    {
        $target = TaskBoard::tryFrom((string) ($action['board'] ?? ''));
        if ($target === null) {
            return ['Escolha o quadro de destino.'];
        }
        if ($action['type'] === 'move_board' && $target === $board) {
            return ['Escolha um quadro diferente deste para mover.'];
        }
        $status = $action['status'] ?? null;

        return [filled($status) && ! TaskFieldOption::allows('status', $target, (string) $status) ? "O status \"{$status}\" não existe no quadro {$target->label()}." : null];
    }

    /** Erro do valor no tipo do campo, ou null quando o valor serve. */
    private function valueError(string $field, mixed $value, TaskBoard $board, bool $required = false): ?string
    {
        $type = BoardAutomationCatalog::FIELDS[$field]['type'];
        if ($value === null || $value === '') {
            return $required && $type !== 'bool' ? 'Informe o valor do campo.' : null;
        }

        return match ($type) {
            'option' => TaskFieldOption::allows($field, $board, (string) $value) ? null : "\"{$value}\" não é uma opção de ".BoardAutomationCatalog::FIELDS[$field]['label']." no quadro {$board->label()}.",
            'number' => is_numeric($value) && (float) $value >= 0 ? null : 'Informe um número de horas válido.',
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null ? 'Escolha sim ou não.' : null,
            'date' => $value === BoardAutomationCatalog::TODAY || preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) === 1 ? null : 'Informe uma data válida ou "hoje".',
            default => mb_strlen((string) $value) > 500 ? 'O texto deve ter no máximo 500 caracteres.' : null,
        };
    }

    /**
     * @param  array<string, mixed>  $trigger
     * @return array<string, mixed>
     */
    private function cleanTrigger(array $trigger): array
    {
        return match ($trigger['type']) {
            'status_changed' => ['type' => 'status_changed', 'to' => $this->statusList($trigger['to'] ?? []), 'on_create' => (bool) ($trigger['on_create'] ?? false)],
            'field_changed' => ['type' => 'field_changed', 'field' => $trigger['field'], 'from' => $this->cleanValue($trigger['field'], $trigger['from'] ?? null), 'to' => $this->cleanValue($trigger['field'], $trigger['to'] ?? null), 'on_create' => (bool) ($trigger['on_create'] ?? false)],
            'assignee_added' => ['type' => 'assignee_added', 'user_id' => isset($trigger['user_id']) ? (int) $trigger['user_id'] : null],
            'date_arrives' => ['type' => 'date_arrives', 'field' => $trigger['field']],
            default => ['type' => $trigger['type']],
        };
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function cleanAction(array $action): array
    {
        $users = array_values(array_unique(array_map('intval', (array) ($action['users'] ?? []))));

        return match ($action['type']) {
            'set_field' => ['type' => 'set_field', 'field' => $action['field'], 'value' => $this->cleanValue($action['field'], $action['value'] ?? null)],
            'clear_field' => ['type' => 'clear_field', 'field' => $action['field']],
            'assign' => ['type' => 'assign', 'users' => $users, 'actor' => (bool) ($action['actor'] ?? false)],
            'unassign' => ['type' => 'unassign', 'users' => $users, 'actor' => (bool) ($action['actor'] ?? false), 'all' => (bool) ($action['all'] ?? false)],
            'move_board', 'derive' => ['type' => $action['type'], 'board' => $action['board'], 'status' => filled($action['status'] ?? null) ? (string) $action['status'] : null],
            'notify' => ['type' => 'notify', 'users' => $users, 'assignees' => (bool) ($action['assignees'] ?? false), 'actor' => (bool) ($action['actor'] ?? false), 'message' => filled($action['message'] ?? null) ? trim((string) $action['message']) : null],
            'comment' => ['type' => 'comment', 'text' => trim((string) $action['text'])],
            default => ['type' => $action['type']],
        };
    }

    /** Valor guardado no tipo do campo; "@today" fica como está nas datas. */
    private function cleanValue(string $field, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match (BoardAutomationCatalog::FIELDS[$field]['type']) {
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'number' => (float) $value,
            default => trim((string) $value),
        };
    }

    /**
     * @return list<string>
     */
    private function statusList(mixed $value): array
    {
        $list = is_array($value) ? $value : [$value];

        return array_values(array_unique(array_filter(array_map(fn (mixed $status): string => trim((string) $status), $list), fn (string $status): bool => $status !== '')));
    }

    private function board(): TaskBoard
    {
        return $this->editedAutomation()?->board ?? TaskBoard::from((string) $this->input('board'));
    }

    private function editedAutomation(): ?BoardAutomation
    {
        $automation = $this->route('boardAutomation');

        return $automation instanceof BoardAutomation ? $automation : null;
    }
}
