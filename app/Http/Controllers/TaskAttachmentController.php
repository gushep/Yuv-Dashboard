<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTaskAttachmentRequest;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Services\TaskAttachmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Anexos das tasks do Metrics: listar os da task, enviar (na task ou num comentário), abrir/baixar e excluir.
 */
class TaskAttachmentController extends Controller
{
    public function __construct(private TaskAttachmentService $attachments) {}

    /**
     * Anexos soltos na task (os dos comentários vêm junto de cada comentário).
     */
    public function index(Task $task): JsonResponse
    {
        $attachments = $task->attachments()->whereNull('task_comment_id')->with('user')->oldest()->oldest('id')->get();

        return response()->json([
            'attachments' => $attachments->map(fn (TaskAttachment $attachment): array => $this->attachments->payload($attachment))->values()->all(),
        ]);
    }

    public function store(StoreTaskAttachmentRequest $request, Task $task): JsonResponse
    {
        $comment = $request->filled('task_comment_id') ? $task->comments()->findOrFail($request->integer('task_comment_id')) : null;
        Gate::authorize($comment === null ? 'update' : 'comment', $task);
        $attachment = $this->attachments->store($task, $request->file('file'), $request->user(), $comment);

        return response()->json(['attachment' => $this->attachments->payload($attachment)], 201);
    }

    /**
     * Abre ou baixa o anexo; com `?download=1` sempre baixa (o botão Baixar do visualizador).
     */
    public function show(Request $request, TaskAttachment $attachment): Response|RedirectResponse
    {
        abort_unless($this->attachments->isVisible($attachment), 404);
        Gate::authorize('view', $attachment->task);

        return $this->attachments->response($attachment, $request->boolean('download'));
    }

    /**
     * O arquivo para o visualizador na tela, com a mesma permissão do link normal.
     */
    public function preview(TaskAttachment $attachment): Response|RedirectResponse
    {
        abort_unless($this->attachments->isVisible($attachment), 404);
        Gate::authorize('view', $attachment->task);

        return $this->attachments->previewResponse($attachment);
    }

    public function destroy(Request $request, TaskAttachment $attachment): JsonResponse
    {
        abort_unless($this->attachments->isVisible($attachment), 404);
        Gate::authorize($attachment->task_comment_id === null ? 'update' : 'comment', $attachment->task);
        abort_unless($this->attachments->canDelete($attachment, $request->user()), 403, 'Você não pode excluir este anexo.');
        $this->attachments->delete($attachment, $request->user());

        return response()->json(['deleted' => true]);
    }
}
