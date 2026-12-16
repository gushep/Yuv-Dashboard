<?php

namespace App\Http\Controllers;

use App\Http\Requests\TaskSavedViewRequest;
use App\Models\TaskSavedView;
use App\Models\TaskViewDraft;
use App\Models\TaskViewPreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * O que a tela Tarefas lembra de cada pessoa, no servidor (vale em qualquer computador): a visão que abre sempre, a
 * última usada e os ajustes não salvos de cada visão (rascunho), que não mudam a visão de mais ninguém.
 */
class TaskViewPreferenceController extends Controller
{
    /**
     * Grava a visão que abre sempre ("Abrir sempre nesta visão"; null volta a abrir a última usada) e/ou a última
     * visão usada. Só valem visões que a pessoa enxerga.
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'defaultViewId' => ['sometimes', 'nullable', 'integer'],
            'lastViewId' => ['sometimes', 'nullable', 'integer'],
        ]);
        $user = $request->user();
        foreach ($data as $key => $id) {
            $view = $id === null ? null : TaskSavedView::query()->find($id);
            if ($id !== null && ($view === null || $user->cannot('view', $view))) {
                throw ValidationException::withMessages([$key => 'Visão não encontrada.']);
            }
        }
        $changes = [];
        foreach (['defaultViewId' => 'default_view_id', 'lastViewId' => 'last_view_id'] as $key => $column) {
            if (array_key_exists($key, $data)) {
                $changes[$column] = $data[$key];
            }
        }
        $preference = TaskViewPreference::query()->updateOrCreate(['user_id' => $user->id], $changes);

        return response()->json(['preferences' => ['defaultViewId' => $preference->default_view_id, 'lastViewId' => $preference->last_view_id]]);
    }

    /** Guarda (ou troca) os ajustes não salvos da pessoa nesta visão. */
    public function saveDraft(Request $request, TaskSavedView $taskSavedView): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', Rule::in(TaskSavedView::MODES)],
            ...TaskSavedViewRequest::configRules('required'),
        ], ['config.array' => 'Configuração desconhecida na visão.']);
        $draft = TaskViewDraft::query()->updateOrCreate(
            ['user_id' => $request->user()->id, 'task_saved_view_id' => $taskSavedView->id],
            ['mode' => $data['mode'], 'config' => $data['config']],
        );

        return response()->json(['draft' => self::presentDraft($draft)]);
    }

    /** "Restaurar visão": descarta os ajustes não salvos da pessoa nesta visão. */
    public function discardDraft(Request $request, TaskSavedView $taskSavedView): JsonResponse
    {
        TaskViewDraft::query()->where('user_id', $request->user()->id)->where('task_saved_view_id', $taskSavedView->id)->delete();

        return response()->json(['deleted' => true]);
    }

    /**
     * @return array{viewId: int, mode: string, config: object, updatedAt: ?string}
     */
    public static function presentDraft(TaskViewDraft $draft): array
    {
        return [
            'viewId' => $draft->task_saved_view_id,
            'mode' => $draft->mode,
            'config' => (object) $draft->config,
            'updatedAt' => $draft->updated_at?->toIso8601String(),
        ];
    }
}
