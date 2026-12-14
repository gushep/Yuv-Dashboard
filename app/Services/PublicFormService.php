<?php

namespace App\Services;

use App\Models\Sprint;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskFieldOption;
use App\Models\User;
use App\Notifications\FormSubmissionNotification;
use App\PublicForm;
use App\Support\SprintRules;
use App\TaskBoard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Recebe o envio de um formulário público: cria a task no Funil com status "Novo" (ou, no chamado de suporte com as
 * tasks no Metrics, em Tarefas com os campos do Novo Ticket, vindos do TaskIntake), guarda os anexos no bucket, registra
 * a criação no histórico com a origem "form" e avisa no sininho quem acompanha o Funil.
 */
class PublicFormService
{
    /** Campos do formulário que têm coluna própria na task; os demais vão para o fim da descrição. */
    private const TASK_COLUMNS = ['title', 'requester_name', 'requester_email', 'client', 'priority', 'description', 'requirements'];

    /**
     * @param  array<string, mixed>  $answers  respostas já validadas
     * @param  list<UploadedFile>  $files
     * @param  array<string, mixed>  $attributes  colunas da task que substituem as do Funil (chamado de suporte em Tarefas)
     * @param  Sprint|null  $sprint  sprint em que a task entra
     */
    public function submit(PublicForm $form, array $answers, array $files = [], array $attributes = [], ?Sprint $sprint = null): Task
    {
        $task = DB::transaction(function () use ($form, $answers, $files, $attributes, $sprint): Task {
            $board = $form->board();
            // Sem eventos do modelo: o observer gravaria a criação com a origem "metrics"; aqui a origem é o formulário.
            $task = Task::withoutEvents(fn (): Task => Task::query()->create([
                'board' => $board,
                'position' => (int) Task::withTrashed()->where('board', $board->value)->max('position') + 1,
                'name' => $this->text($answers['title'] ?? ''),
                'status' => PublicForm::STATUS,
                'type' => $this->funnelType($form, $answers),
                'priority' => $this->funnelPriority($answers),
                'client' => $this->text($answers['client'] ?? '') ?: null,
                'module' => $this->text($answers['module'] ?? '') ?: null,
                'description' => $this->description($form, $answers),
                'requirements' => $this->text($answers['requirements'] ?? '') ?: null,
                'requester_name' => $this->text($answers['requester_name'] ?? ''),
                'requester_email' => mb_strtolower($this->text($answers['requester_email'] ?? '')),
                ...$attributes,
            ]));
            $task->recordEvent('created', null, $task->board->value, null, 'form');
            if ($sprint !== null) {
                $task->sprints()->sync([$sprint->getKey()]);
                $task->recordEvent('sprints', [], [(int) $sprint->getKey()], null, 'form');
                $task->fillPlannedForSprint();
            }

            foreach ($files as $file) {
                TaskAttachment::query()->create([
                    'task_id' => $task->getKey(),
                    'name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'mime' => mb_substr((string) ($file->getMimeType() ?: 'application/octet-stream'), 0, 120),
                    'size' => (int) $file->getSize(),
                    'path' => TaskAttachmentService::upload((int) $task->getKey(), $file),
                ]);
            }

            return $task;
        });

        Log::info('Task criada pelo formulário público.', ['task' => $task->getKey(), 'form' => $form->value]);
        $this->notifyFunnelWatchers($form, $task);

        return $task;
    }

    /**
     * Quem acompanha o Funil: quem tem as notificações do sininho ligadas e pode atualizar cards (tela Tarefas e
     * permissão "Atualizar cards"), que é quem faz a triagem das demandas. Quando o Funil ganhar tela própria, a regra
     * muda só aqui.
     *
     * @return Collection<int, User>
     */
    public function funnelWatchers(): Collection
    {
        return User::query()->where('can_update_items', true)->get()
            ->filter(fn (User $user): bool => $user->notificationPreferences()->wantsPlatform() && $user->canUpdateItems())
            ->values();
    }

    private function notifyFunnelWatchers(PublicForm $form, Task $task): void
    {
        foreach ($this->funnelWatchers() as $user) {
            $user->notify(new FormSubmissionNotification($form, $task));
        }
    }

    /**
     * Descrição escrita pelo solicitante e, no fim, as respostas que não têm coluna na task. Também usada pelo TaskIntake
     * (botões Nova Demanda e Novo Ticket), para a task ficar igual à do formulário público.
     *
     * @param  array<string, mixed>  $answers
     */
    public function description(PublicForm $form, array $answers): string
    {
        $description = $this->text($answers['description'] ?? '');
        $extra = [];
        foreach ($form->fields() as $field) {
            if (in_array($field['key'], self::TASK_COLUMNS, true)) {
                continue;
            }
            $value = $answers[$field['key']] ?? null;
            $value = is_array($value) ? implode(', ', array_map(fn (mixed $item): string => $this->text($item), $value)) : $this->text($value);
            if ($value === '') {
                continue;
            }
            if ($field['kind'] === 'date') {
                $value = date('d/m/Y', (int) strtotime($value));
            }
            $extra[] = $field['kind'] === 'textarea' ? "{$field['label']}:\n{$value}" : "{$field['label']}: {$value}";
        }

        return $extra === [] ? $description : $description."\n\nRespostas do formulário\n".implode("\n", $extra);
    }

    /**
     * Tipo da task no Funil: a opção de tipo do Funil equivalente ao tipo escolhido no formulário (Feature, Melhoria,
     * Relatório...), para a demanda seguir com ele ao Backlog e a Tarefas; sem equivalente, o tipo que identifica o
     * formulário. Também usado pelo TaskIntake (botão Nova Demanda).
     *
     * @param  array<string, mixed>  $answers
     */
    public function funnelType(PublicForm $form, array $answers): string
    {
        return $this->funnelLabel('type', $this->text($answers['category'] ?? '')) ?? $form->taskType();
    }

    /**
     * Prioridade escrita como na opção do Funil quando só muda acento ou maiúsculas (ex.: "Crítico" e "Critico"); sem
     * equivalente, a resposta como veio. Também usada pelo TaskIntake.
     *
     * @param  array<string, mixed>  $answers
     */
    public function funnelPriority(array $answers): ?string
    {
        $priority = $this->text($answers['priority'] ?? '');

        return $priority === '' ? null : ($this->funnelLabel('priority', $priority) ?? $priority);
    }

    /** Rótulo da opção do campo no Funil igual ao valor, sem diferenciar acento e maiúsculas. */
    private function funnelLabel(string $field, string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        return collect(TaskFieldOption::labels($field, TaskBoard::Funnel))->pluck('label')
            ->first(fn (string $label): bool => SprintRules::normalize($label) === SprintRules::normalize($value));
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
