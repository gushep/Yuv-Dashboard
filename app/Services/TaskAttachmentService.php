<?php

namespace App\Services;

use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;

/**
 * Anexos das tasks e dos comentários, guardados no bucket. O tipo gravado é o detectado pelo conteúdo do arquivo (não o
 * informado pelo navegador); na visualização só imagens comuns abrem na tela, o resto (inclusive SVG) é baixado.
 *
 * @phpstan-type AttachmentPayload array{id: int, taskId: int, commentId: int|null, name: string, mime: string, size: int, isImage: bool, url: string, uploadedBy: array{id: int, name: string}|null, createdAt: string|null}
 */
class TaskAttachmentService
{
    /** Imagens que o navegador mostra sem risco de executar script (SVG fica de fora). */
    private const INLINE_MIMES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp'];

    /**
     * Guarda o arquivo na task ou num comentário dela. Anexo solto na task entra no histórico.
     */
    public function store(Task $task, UploadedFile $file, ?User $actor, ?TaskComment $comment = null): TaskAttachment
    {
        $path = self::upload((int) $task->getKey(), $file);

        return DB::transaction(function () use ($task, $file, $actor, $comment, $path): TaskAttachment {
            $attachment = $task->attachments()->create([
                'task_comment_id' => $comment?->getKey(),
                'user_id' => $actor?->getKey(),
                'name' => self::safeName($file->getClientOriginalName()),
                'mime' => mb_substr((string) ($file->getMimeType() ?: 'application/octet-stream'), 0, 120),
                'size' => (int) $file->getSize(),
                'path' => $path,
            ]);
            if ($comment === null) {
                $task->recordEvent('attachment', null, $attachment->getKey(), $actor);
            }

            return $attachment;
        });
    }

    /**
     * Apaga o anexo de vez (o arquivo sai do bucket depois que a exclusão é confirmada). O anexo solto na task fica registrado no histórico.
     */
    public function delete(TaskAttachment $attachment, ?User $actor): void
    {
        DB::transaction(function () use ($attachment, $actor): void {
            if ($attachment->task_comment_id === null) {
                $attachment->task?->recordEvent('attachment', $attachment->getKey(), null, $actor);
            }
            $attachment->delete();
            if ($attachment->path !== null) {
                DB::afterCommit(fn () => Storage::disk('attachments')->delete($attachment->path));
            }
        });
    }

    /**
     * Pode apagar quem edita a task ou quem enviou e ainda pode comentar no quadro.
     */
    public function canDelete(TaskAttachment $attachment, User $user): bool
    {
        return $attachment->task !== null && ($user->can('update', $attachment->task)
            || ((int) $attachment->user_id === (int) $user->getKey() && $user->can('comment', $attachment->task)));
    }

    /**
     * Anexo visível: a task e, quando houver, o comentário não foram excluídos.
     */
    public function isVisible(TaskAttachment $attachment): bool
    {
        if ($attachment->task === null) {
            return false;
        }

        return $attachment->task_comment_id === null || $attachment->comment !== null;
    }

    /**
     * Imagens comuns inline, o resto como download; o nome vai escapado no cabeçalho. Do bucket, redireciona para um
     * link temporário; anexo antigo sai direto dos bytes do banco.
     */
    public function response(TaskAttachment $attachment): Response|RedirectResponse
    {
        $inline = in_array($attachment->mime, self::INLINE_MIMES, true);
        $name = self::safeName((string) $attachment->name);
        $fallback = trim((string) preg_replace('/[^A-Za-z0-9._ -]/', '_', Str::ascii($name)));
        $type = filled($attachment->mime) ? (string) $attachment->mime : 'application/octet-stream';
        $disposition = HeaderUtils::makeDisposition(
            $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
            $name,
            $fallback !== '' ? $fallback : 'anexo',
        );
        if ($attachment->path !== null) {
            return redirect()->away(Storage::disk('attachments')->temporaryUrl($attachment->path, now()->addMinutes(5), [
                'ResponseContentType' => $type,
                'ResponseContentDisposition' => $disposition,
            ]));
        }
        $data = (string) $attachment->data;

        return response($data, 200, [
            'Content-Type' => $type,
            'Content-Length' => (string) strlen($data),
            'Content-Disposition' => $disposition,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
        ]);
    }

    /**
     * Dados do anexo para as telas, sem os bytes.
     *
     * @return AttachmentPayload
     */
    public function payload(TaskAttachment $attachment): array
    {
        return [
            'id' => (int) $attachment->getKey(),
            'taskId' => (int) $attachment->task_id,
            'commentId' => $attachment->task_comment_id === null ? null : (int) $attachment->task_comment_id,
            'name' => (string) $attachment->name,
            'mime' => (string) $attachment->mime,
            'size' => (int) $attachment->size,
            'isImage' => in_array($attachment->mime, self::INLINE_MIMES, true),
            'url' => route('task-attachments.show', $attachment),
            'uploadedBy' => $attachment->user ? ['id' => (int) $attachment->user->getKey(), 'name' => (string) $attachment->user->name] : null,
            'createdAt' => $attachment->created_at?->toIso8601String(),
        ];
    }

    /**
     * Grava o arquivo (ou os bytes) no bucket e devolve o caminho. Falha vira erro para quem enviou, sem registro.
     */
    public static function upload(int $taskId, UploadedFile|string $file, string $name = ''): string
    {
        $extension = pathinfo($file instanceof UploadedFile ? $file->getClientOriginalName() : $name, PATHINFO_EXTENSION);
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower($extension));
        $path = Str::uuid().($extension === '' ? '' : ".{$extension}");
        $stream = $file instanceof UploadedFile ? fopen($file->getRealPath(), 'r') : $file;
        try {
            $saved = Storage::disk('attachments')->put($path, $stream);
        } catch (Throwable $exception) {
            report($exception);
            $saved = false;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        abort_unless($saved, 503, 'Não foi possível guardar o arquivo. Tente novamente.');

        return $path;
    }

    /**
     * Nome de arquivo sem caminho nem caracteres de controle, com até 255 caracteres (preserva a extensão).
     */
    public static function safeName(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '_', $name));

        return $name === '' ? 'anexo' : mb_substr($name, -255);
    }
}
