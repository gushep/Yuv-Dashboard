<?php

namespace App\Services;

use App\AttachmentPreview;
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
 * informado pelo navegador). O link normal abre só imagens comuns na tela e baixa o resto (inclusive SVG); o do
 * visualizador (`previewUrl`) serve inline o que o navegador consegue mostrar, conforme `preview`.
 *
 * @phpstan-type AttachmentPayload array{id: int, taskId: int, commentId: int|null, name: string, mime: string, size: int, isImage: bool, url: string, downloadUrl: string, preview: string, previewUrl: string|null, uploadedBy: array{id: int, name: string}|null, createdAt: string|null}
 */
class TaskAttachmentService
{
    /** Imagens que o navegador mostra sem risco de executar script (SVG fica de fora). */
    private const INLINE_MIMES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp'];

    /** Política dos arquivos servidos pelo próprio app: nada roda, nem acessa a origem do app. */
    private const STRICT_POLICY = "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox";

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
     * link temporário; anexo antigo sai direto dos bytes do banco. `$download` força o download também das imagens.
     */
    public function response(TaskAttachment $attachment, bool $download = false): Response|RedirectResponse
    {
        $inline = ! $download && in_array($attachment->mime, self::INLINE_MIMES, true);
        $type = filled($attachment->mime) ? (string) $attachment->mime : 'application/octet-stream';

        return $this->send($attachment, $inline, $type, self::STRICT_POLICY);
    }

    /**
     * Arquivo para o visualizador: inline e com o tipo da categoria (texto sempre como texto puro). HTML servido pelo
     * próprio app roda numa origem opaca (CSP sandbox sem allow-same-origin); o do bucket já vem de outra origem.
     * O que o navegador não exibe sai como download.
     */
    public function previewResponse(TaskAttachment $attachment): Response|RedirectResponse
    {
        $preview = $this->preview($attachment);
        $type = $preview->contentType($attachment->mime, pathinfo((string) $attachment->name, PATHINFO_EXTENSION));
        $policy = match ($preview) {
            AttachmentPreview::Html => 'sandbox allow-scripts allow-popups allow-forms allow-modals',
            AttachmentPreview::Pdf => null,
            default => self::STRICT_POLICY,
        };

        return $this->send($attachment, $preview !== AttachmentPreview::None, $type, $policy);
    }

    public function preview(TaskAttachment $attachment): AttachmentPreview
    {
        return AttachmentPreview::fromFile($attachment->mime, pathinfo((string) $attachment->name, PATHINFO_EXTENSION));
    }

    /**
     * Do bucket, redireciona para um link temporário com o tipo e a disposição sobrescritos; anexo antigo sai dos bytes do banco.
     */
    private function send(TaskAttachment $attachment, bool $inline, string $type, ?string $policy): Response|RedirectResponse
    {
        $name = self::safeName((string) $attachment->name);
        $fallback = trim((string) preg_replace('/[^A-Za-z0-9._ -]/', '_', Str::ascii($name)));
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

        return response($data, 200, array_filter([
            'Content-Type' => $type,
            'Content-Length' => (string) strlen($data),
            'Content-Disposition' => $disposition,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => $policy,
        ], fn (?string $value): bool => $value !== null));
    }

    /**
     * Dados do anexo para as telas, sem os bytes.
     *
     * @return AttachmentPayload
     */
    public function payload(TaskAttachment $attachment): array
    {
        $preview = $this->preview($attachment);

        return [
            'id' => (int) $attachment->getKey(),
            'taskId' => (int) $attachment->task_id,
            'commentId' => $attachment->task_comment_id === null ? null : (int) $attachment->task_comment_id,
            'name' => (string) $attachment->name,
            'mime' => (string) $attachment->mime,
            'size' => (int) $attachment->size,
            'isImage' => in_array($attachment->mime, self::INLINE_MIMES, true),
            'url' => route('task-attachments.show', $attachment),
            'downloadUrl' => route('task-attachments.show', [$attachment, 'download' => 1]),
            'preview' => $preview->value,
            'previewUrl' => $preview === AttachmentPreview::None ? null : route('task-attachments.preview', $attachment),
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
