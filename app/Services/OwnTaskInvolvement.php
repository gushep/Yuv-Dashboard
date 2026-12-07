<?php

namespace App\Services;

use App\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * Quem está envolvido numa task própria do Metrics: responsáveis, quem criou, quem mudou algo no histórico, quem
 * comentou, quem foi marcado num comentário e quem anexou arquivo. Base única dos avisos das tasks próprias
 * (comentários, mudanças pelo histórico e resumo diário); o equivalente para os cards do Monday é o TaskInvolvement.
 */
class OwnTaskInvolvement
{
    /**
     * @return list<int>
     */
    public function userIds(Task $task): array
    {
        $ids = [
            ...$task->assignees()->pluck('users.id')->all(),
            $task->created_by,
            ...$task->events()->reorder()->whereNotNull('user_id')->distinct()->pluck('user_id')->all(),
            ...$task->comments()->reorder()->whereNotNull('user_id')->distinct()->pluck('user_id')->all(),
            ...DB::table('task_comment_mentions')->join('task_comments', 'task_comments.id', '=', 'task_comment_mentions.task_comment_id')
                ->where('task_comments.task_id', $task->getKey())->whereNull('task_comments.deleted_at')->distinct()->pluck('task_comment_mentions.user_id')->all(),
            ...$task->attachments()->whereNotNull('user_id')->distinct()->pluck('user_id')->all(),
        ];

        return array_values(array_unique(array_map('intval', array_filter($ids))));
    }
}
