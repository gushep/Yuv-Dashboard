<?php

namespace App\Services;

use App\Models\Task;
use App\Models\TaskComment;
use App\Models\User;
use App\TaskBoard;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/** Referências e comentários de tasks nas cerimônias, sem confundir códigos locais com ids antigos do Monday. */
class CeremonyTasks
{
    public function find(string $id, ?User $user = null, bool $includeBacklog = false): Task
    {
        $task = Task::query()->whereIn('board', $includeBacklog ? [TaskBoard::Tasks, TaskBoard::Backlog] : [TaskBoard::Tasks])->whereNull('archived_at')->find($id)
            ?? throw new RuntimeException('Task não encontrada no quadro Tarefas do Metrics.');
        if ($user !== null) {
            Gate::forUser($user)->authorize('view', $task);
        }

        return $task;
    }

    /** Um link ?task= identifica explicitamente o código local; sem ele, o id antigo continua sendo do Monday. */
    public function reference(?string $id, ?string $url, ?int $taskId = null, bool $includeBacklog = false): ?Task
    {
        if ($taskId === null && $url !== null) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $taskId = isset($query['task']) && is_scalar($query['task']) && ctype_digit((string) $query['task']) ? (int) $query['task'] : null;
        }
        $query = Task::query()->whereIn('board', $includeBacklog ? [TaskBoard::Tasks, TaskBoard::Backlog] : [TaskBoard::Tasks])->whereNull('archived_at');

        return $taskId !== null ? $query->find($taskId) : ($id === null ? null : $query->where('monday_item_id', $id)->first());
    }

    public function comment(Task $task, User $user, string $text): TaskComment
    {
        Gate::forUser($user)->authorize('comment', $task);

        return app(TaskCommentService::class)->create($task, $user, $text);
    }

    public function link(Task $task): string
    {
        return route('screen', ['screen' => 'tarefas', 'task' => $task->id], false);
    }

    public function plain(string $html): string
    {
        $html = (string) preg_replace('/<(?:br\s*\/?|\/p|\/div|\/li)>/i', "\n", $html);

        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
