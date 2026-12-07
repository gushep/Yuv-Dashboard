<?php

namespace App\Models;

use Database\Factories\CardAttachmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Arquivo anexado a um card (ou a um comentário dele), guardado no bucket.
 *
 * @property int $id
 * @property string $item_id
 * @property string|null $comment_id
 * @property int|null $user_id
 * @property string $path
 * @property string $name
 * @property int $size
 */
#[Fillable(['item_id', 'comment_id', 'user_id', 'path', 'name', 'size'])]
class CardAttachment extends Model
{
    /** @use HasFactory<CardAttachmentFactory> */
    use HasFactory;

    public function extension(): string
    {
        return strtolower(pathinfo($this->name, PATHINFO_EXTENSION));
    }
}
