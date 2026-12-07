<?php

namespace App\Notifications;

use App\Models\Task;
use App\Models\User;
use App\PublicForm;
use App\Services\OwnTaskChangeReader;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Aviso no sininho de uma task nova enviada por um formulário público (demanda, suporte ou Roadmap). Leva à tela
 * Tarefas do Metrics com o modal da task aberto (?task=ID); task_id deixa o sininho abrir o modal sem recarregar.
 */
class FormSubmissionNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly PublicForm $form, public readonly Task $task) {}

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(User $notifiable): array
    {
        $details = array_filter([$this->task->type, $this->task->client, filled($this->task->priority) ? 'Prioridade '.$this->task->priority : null]);

        return [
            'source' => 'form',
            'kind' => 'form',
            'form' => $this->form->value,
            'title' => $this->form->noticeTitle(),
            'task_id' => $this->task->getKey(),
            'item_name' => (string) $this->task->name,
            'text' => 'Protocolo #'.$this->task->getKey().' · '.implode(' · ', $details)."\n".Str::limit((string) $this->task->description, 200),
            'actor' => (string) $this->task->requester_name,
            'url' => OwnTaskChangeReader::taskLink((int) $this->task->getKey()),
            'occurred_at' => now()->toIso8601String(),
        ];
    }
}
