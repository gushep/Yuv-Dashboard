<?php

namespace App\Models;

use Database\Factories\MondayItemCommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Comentário (update) de um card do Monday, copiado para avisar os envolvidos e montar o resumo diário.
 * Comentário publicado pelo Metrics fica com o dono do token como criador; o autor real vem em author_name.
 *
 * @property Carbon $posted_at
 * @property Carbon|null $notified_at
 */
#[Fillable(['monday_update_id', 'board_id', 'item_id', 'creator_id', 'author_name', 'body', 'mentions', 'posted_at', 'notified_at'])]
class MondayItemComment extends Model
{
    /** @use HasFactory<MondayItemCommentFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['posted_at' => 'datetime', 'notified_at' => 'datetime', 'mentions' => 'array'];
    }
}
