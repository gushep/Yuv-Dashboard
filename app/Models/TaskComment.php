<?php

namespace App\Models;

use Database\Factories\TaskCommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Comentário de uma task. As menções vão no texto como @[Nome](user:ID) e ficam também na tabela de menções, para os
 * avisos e para quem foi marcado contar como envolvido.
 *
 * @property Carbon|null $edited_at
 */
#[Fillable(['task_id', 'user_id', 'author_name', 'body', 'monday_update_id', 'edited_at'])]
class TaskComment extends Model
{
    /** @use HasFactory<TaskCommentFactory> */
    use HasFactory, SoftDeletes;

    /** Menção no texto: @[Nome](user:12). */
    public const MENTION_PATTERN = '/@\[([^\]\n]{1,120})\]\(user:(\d{1,20})\)/u';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['edited_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Task, $this>
     */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function mentions(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'task_comment_mentions');
    }

    /**
     * @return HasMany<TaskAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(TaskAttachment::class);
    }

    /**
     * Ids das pessoas marcadas no texto que existem no Metrics.
     *
     * @return list<int>
     */
    public static function mentionedUserIds(string $body): array
    {
        preg_match_all(self::MENTION_PATTERN, $body, $matches);
        $ids = array_values(array_unique(array_map('intval', $matches[2])));

        return $ids === [] ? [] : User::query()->whereKey($ids)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /** Grava as menções a partir do texto atual. */
    public function syncMentions(): void
    {
        $this->mentions()->sync(self::mentionedUserIds((string) $this->body));
    }

    /** Nome de quem escreveu: o usuário do Metrics ou o autor guardado na importação. */
    public function authorName(): string
    {
        return (string) ($this->user?->name ?? $this->author_name ?? 'Alguém');
    }
}
