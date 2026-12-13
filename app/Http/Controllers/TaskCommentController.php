<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTaskCommentRequest;
use App\Http\Requests\UpdateTaskCommentRequest;
use App\Models\Task;
use App\Models\TaskComment;
use App\Services\TaskCommentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;

/**
 * Comentários das tasks do Metrics (modal da task): listar, criar com menções e anexos, editar e excluir.
 */
class TaskCommentController extends Controller
{
    public function __construct(private TaskCommentService $comments) {}

    public function index(Request $request, Task $task): JsonResponse
    {
        $comments = $task->comments()->reorder()->latest('created_at')->latest('id')
            ->with(['user', 'mentions', 'attachments.user'])->get();
        $comments->each(fn (TaskComment $comment): TaskComment => $comment->setRelation('task', $task));

        return response()->json([
            'comments' => $comments->map(fn (TaskComment $comment): array => $this->comments->payload($comment, $request->user()))->values()->all(),
        ]);
    }

    public function store(StoreTaskCommentRequest $request, Task $task): JsonResponse
    {
        /** @var list<UploadedFile> $files */
        $files = array_values($request->file('files', []));
        $comment = $this->comments->create($task, $request->user(), (string) $request->input('body', ''), $files);

        return response()->json(['comment' => $this->comments->payload($comment, $request->user())], 201);
    }

    public function update(UpdateTaskCommentRequest $request, TaskComment $comment): JsonResponse
    {
        abort_if($comment->task === null, 404);
        Gate::authorize('comment', $comment->task);
        $comment = $this->comments->update($comment, $request->user(), (string) $request->input('body', ''));

        return response()->json(['comment' => $this->comments->payload($comment->fresh(), $request->user())]);
    }

    public function destroy(Request $request, TaskComment $comment): JsonResponse
    {
        abort_if($comment->task === null, 404);
        Gate::authorize('comment', $comment->task);
        $this->comments->delete($comment, $request->user());

        return response()->json(['deleted' => true]);
    }
}
