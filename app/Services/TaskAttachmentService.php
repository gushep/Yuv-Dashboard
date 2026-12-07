<?php

namespace App\Services;

use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Anexos das tasks e dos comentários, guardados no banco. O tipo gravado é o detectado pelo conteúdo do arquivo (não o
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
        return DB::transaction(function () use ($task, $file, $actor, $comment): TaskAttachment {
            $attachment = $task->attachments()->create([
                'task_comment_id' => $comment?->getKey(),
                'user_id' => $actor?->getKey(),
                'name' => self::safeName($file->getClientOriginalName()),
                'mime' => mb_substr((string) ($file->getMimeType() ?: 'application/octet-stream'), 0, 120),
                'size' => (int) $file->getSize(),
                'data' => (string) file_get_contents($file->getRealPath()),
            ]);
            if ($comment === null) {
                $task->recordEvent('attachment', null, $attachment->getKey(), $actor);
            }

            return $attachment;
        });
    }

    /**
     * Apaga o anexo de vez (os bytes saem do banco). O anexo solto na task fica registrado no histórico.
     */
    public function delete(TaskAttachment $attachment, ?User $actor): void
    {
        DB::transaction(function () use ($attachment, $actor): void {
            if ($attachment->task_comment_id === null) {
                $attachment->task?->recordEvent('attachment', $attachment->getKey(), null, $actor);
            }
            $attachment->delete();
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
     * Resposta com os bytes: imagens comuns inline, o resto como download; o nome vai escapado no cabeçalho.
     */
    public function response(TaskAttachment $attachment): Response
    {
        $inline = in_array($attachment->mime, self::INLINE_MIMES, true);
        $name = self::safeName((string) $attachment->name);
        $fallback = trim((string) preg_replace('/[^A-Za-z0-9._ -]/', '_', Str::ascii($name)));
        $data = (string) $attachment->data;

        return response($data, 200, [
            'Content-Type' => filled($attachment->mime) ? $attachment->mime : 'application/octet-stream',
            'Content-Length' => (string) strlen($data),
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                $name,
                $fallback !== '' ? $fallback : 'anexo',
            ),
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
     * Nome de arquivo sem caminho nem caracteres de controle, com até 255 caracteres (preserva a extensão).
     */
    public static function safeName(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '_', $name));

        return $name === '' ? 'anexo' : mb_substr($name, -255);
    }
}
