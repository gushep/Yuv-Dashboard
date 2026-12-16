<?php

namespace App\Models;

use Database\Factories\TaskViewPreferenceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Preferências da pessoa na tela Tarefas: a visão que abre sempre ("Abrir sempre nesta visão") e a última usada.
 *
 * @property int|null $default_view_id
 * @property int|null $last_view_id
 */
#[Fillable(['user_id', 'default_view_id', 'last_view_id'])]
class TaskViewPreference extends Model
{
    /** @use HasFactory<TaskViewPreferenceFactory> */
    use HasFactory;

    /**
     * Visão que a tela abre, entre as que a pessoa enxerga (na ordem das abas): a escolhida em "Abrir sempre nesta
     * visão"; sem ela, a última usada; sem as duas (ou se sumiram), a primeira visão padrão.
     *
     * @param  Collection<int, TaskSavedView>  $views
     */
    public static function initialViewId(?self $preference, Collection $views): ?int
    {
        $ids = $views->pluck('id');
        foreach ([$preference?->default_view_id, $preference?->last_view_id] as $candidate) {
            if ($candidate !== null && $ids->contains($candidate)) {
                return $candidate;
            }
        }

        return $views->firstWhere('shared', true)?->id;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
