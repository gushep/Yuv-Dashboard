<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Foto de perfil guardada no banco (os bytes da imagem e o tipo). Fica numa tabela à parte para o usuário logado não
 * carregar a imagem a cada requisição.
 */
#[Fillable(['user_id', 'mime', 'data'])]
#[Hidden(['data'])]
class UserAvatar extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
