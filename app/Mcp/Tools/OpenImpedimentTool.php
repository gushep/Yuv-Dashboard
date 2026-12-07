<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OwnTasks;
use App\Models\DailyAction;
use App\Models\MondayConnection;
use App\Models\Sprint;
use App\Models\User;
use App\Support\SprintRules;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use RuntimeException;

/**
 * Abre uma pendência ou impedimento na Daily de hoje da sprint, como o botão da tela Daily. Com card e a permissão
 * "Atualizar cards", o card recebe o aviso de pendência no Monday.
 */
#[Name('open-impediment')]
#[Description('Abre uma pendência ou impedimento na Daily de hoje da sprint (atual ou informada), com responsável e card do Monday opcionais. Com card e a permissão de atualizar cards, o card recebe um comentário de nova pendência. Mostre os dados à pessoa e só abra depois que ela confirmar. Exige acesso à tela Daily Scrum.')]
#[IsReadOnly(false)]
#[IsDestructive(false)]
class OpenImpedimentTool extends ImpedimentTool
{
    public function description(): string
    {
        return OwnTasks::enabled()
            ? 'Abre uma pendência ou impedimento na Daily de hoje da sprint (atual ou informada), com responsável e task do Metrics opcionais (task_id, ou item_id do card no Monday que a task espelha). Com task e a permissão de comentar no quadro dela, a task recebe um comentário de nova pendência. Mostre os dados à pessoa e só abra depois que ela confirmar. Exige acesso à tela Daily Scrum.'
            : parent::description();
    }

    protected function data(Request $request, User $user): array
    {
        if (OwnTasks::enabled()) {
            return $this->ownData($request, $user);
        }
        $data = $request->validate([
            'description' => ['required', 'string', 'max:2000'],
            'responsible' => ['nullable', 'string', 'max:255'],
            'item_id' => ['nullable', 'string', 'regex:/^\d{1,20}$/'],
        ], [
            'description.required' => 'Descreva a pendência ou o impedimento.',
            'description.max' => 'A descrição deve ter no máximo 2.000 caracteres.',
            'item_id.regex' => 'O id do card deve ter só números.',
        ]);
        $connection = $this->connection();
        $sprint = $this->sprintOrCurrent($this->snapshot($connection), $this->sprintArgument($request));
        if ($sprint < 1) {
            throw new RuntimeException('Não foi possível identificar a sprint atual. Informe a sprint.');
        }
        $action = $this->daily->open($connection, $user, $sprint, $data['description'], $this->responsibleId($data['responsible'] ?? null), $data['item_id'] ?? null);

        return ['opened' => true, 'sprint' => $sprint, 'impediment' => $this->present($action)];
    }

    /**
     * Impedimento ligado a uma task própria: abre na Daily sem passar pelo Monday e avisa na task por comentário.
     *
     * @return array<string, mixed>
     */
    private function ownData(Request $request, User $user): array
    {
        $data = $request->validate([
            'description' => ['required', 'string', 'max:2000'],
            'responsible' => ['nullable', 'string', 'max:255'],
            'task_id' => ['nullable', 'integer', 'min:1'],
            'item_id' => ['nullable', 'string', 'regex:/^\d{1,20}$/'],
        ], [
            'description.required' => 'Descreva a pendência ou o impedimento.',
            'description.max' => 'A descrição deve ter no máximo 2.000 caracteres.',
            ...OwnTasks::identifierMessages(),
        ]);
        $task = isset($data['task_id']) || isset($data['item_id']) ? OwnTasks::find($data, $user) : null;
        $sprint = $this->sprintArgument($request) ?? Sprint::current()?->number;
        if ($sprint === null || $sprint < 1) {
            throw new RuntimeException('Não foi possível identificar a sprint atual. Informe a sprint.');
        }
        $action = $this->daily->open(MondayConnection::current(), $user, $sprint, $data['description'], $this->responsibleId($data['responsible'] ?? null), null);
        $commentId = null;
        if ($task !== null) {
            $action->update(['item_id' => (string) ($task->monday_item_id ?: $task->id), 'item_name' => (string) $task->name, 'item_url' => OwnTasks::link($task)]);
            $action->load(['daily', 'responsible', 'opener']);
            $commentId = $this->commentOnTask($action, $user, $task, $this->noticeText($action), 'notice_status');
        }

        return ['opened' => true, 'sprint' => $sprint, ...($task ? ['taskId' => $task->id, 'commentId' => $commentId] : []), 'impediment' => $this->present($action)];
    }

    /** Aviso de nova pendência no comentário da task, no mesmo modelo do aviso no card. */
    private function noticeText(DailyAction $action): string
    {
        return implode("\n", [
            '📋 DAILY SCRUM — NOVA PENDÊNCIA',
            '🔴 Questão: '.$action->description,
            '👤 Responsável: '.($action->responsible?->name ?? 'Não informado'),
            '📅 Abertura: '.$action->opened_at->copy()->setTimezone(SprintRules::TIMEZONE)->format('d/m/Y H:i').' · Daily de '.$action->daily->date->format('d/m').' · Sprint '.$action->sprint,
            '🙋 Aberta por: '.($action->opener?->name ?? 'Não informado'),
            '⏳ Status: Pendente',
        ]);
    }

    /**
     * Pessoa cadastrada no Metrics pelo nome ou e-mail (exato ou, sem exato, parte única do nome).
     */
    private function responsibleId(?string $responsible): ?int
    {
        $needle = mb_strtolower(trim((string) $responsible));
        if ($needle === '') {
            return null;
        }
        /** @var Collection<int, User> $people */
        $people = User::query()->orderBy('name')->get(['id', 'name', 'email']);
        $matches = $people->filter(fn (User $person): bool => mb_strtolower($person->name) === $needle || mb_strtolower($person->email) === $needle);
        if ($matches->isEmpty()) {
            $matches = $people->filter(fn (User $person): bool => str_contains(mb_strtolower($person->name), $needle));
        }
        if ($matches->count() === 1) {
            return $matches->first()->id;
        }

        throw new RuntimeException(($matches->isEmpty() ? 'Responsável não encontrado' : 'Mais de uma pessoa com esse nome')
            .'. Pessoas cadastradas no Metrics: '.($matches->isEmpty() ? $people : $matches)->pluck('name')->implode(', ').'.');
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        if (OwnTasks::enabled()) {
            return [
                'description' => $schema->string()->description('Descrição da pendência ou do impedimento (até 2.000 caracteres).')->required(),
                'responsible' => $schema->string()->description('Nome ou e-mail do responsável cadastrado no Metrics (opcional).'),
                ...OwnTasks::identifierSchema($schema),
                'sprint' => $this->sprintSchema($schema),
            ];
        }

        return [
            'description' => $schema->string()->description('Descrição da pendência ou do impedimento (até 2.000 caracteres).')->required(),
            'responsible' => $schema->string()->description('Nome ou e-mail do responsável cadastrado no Metrics (opcional).'),
            'item_id' => $schema->string()->description('Id do card do Monday ligado ao impedimento (opcional; precisa estar nos dados sincronizados).'),
            'sprint' => $this->sprintSchema($schema),
        ];
    }
}
