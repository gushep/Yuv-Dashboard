<?php

namespace App\Services;

use App\AttachmentPreview;
use App\Models\CardAttachment;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;

/**
 * Anexos dos cards no bucket: grava, junta ao detalhe do card e gera o link temporário de leitura.
 */
class CardAttachments
{
    private const IMAGES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp'];

    /** Além das imagens, o que o navegador pode exibir; o resto (HTML, SVG...) sai sempre como download. */
    private const INLINE = ['mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime', 'pdf' => 'application/pdf'];

    public function store(UploadedFile $file, string $itemId, ?string $commentId, User $user): CardAttachment
    {
        $name = Str::limit($file->getClientOriginalName(), 250, '');
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower($file->getClientOriginalExtension()));
        try {
            $path = Storage::disk('attachments')->putFileAs('', $file, Str::uuid().($extension === '' ? '' : ".{$extension}"));
        } catch (Throwable $exception) {
            report($exception);
            $path = false;
        }
        if ($path === false) {
            throw new RuntimeException('Não foi possível guardar o arquivo. Tente novamente.');
        }

        return CardAttachment::create([
            'item_id' => $itemId, 'comment_id' => $commentId, 'user_id' => $user->id,
            'path' => $path, 'name' => $name, 'size' => (int) $file->getSize(),
        ]);
    }

    /**
     * Acrescenta os anexos do bucket ao detalhe do card, no mesmo formato dos arquivos do Monday: todos em `attachments`
     * e os de um comentário também nele.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    public function addTo(array $details, string $itemId): array
    {
        foreach (CardAttachment::query()->where('item_id', $itemId)->orderBy('id')->get() as $attachment) {
            $extension = $attachment->extension();
            $preview = $this->preview($attachment);
            $file = [
                'id' => "local-{$attachment->id}",
                'name' => $attachment->name,
                'url' => route('attachments.show', $attachment, false),
                'downloadUrl' => route('attachments.show', [$attachment, 'download' => 1], false),
                'extension' => $extension,
                'size' => $attachment->size,
                'image' => isset(self::IMAGES[$extension]),
                'preview' => $preview->value,
                'previewUrl' => $preview === AttachmentPreview::None ? null : route('attachments.preview', $attachment, false),
            ];
            $details['attachments'][] = $file;
            foreach ($details['updates'] as &$update) {
                if ($update['id'] === $attachment->comment_id) {
                    $update['assets'][] = $file;
                }
            }
            unset($update);
        }

        return $details;
    }

    /**
     * Link temporário do bucket. No visualizador (`$preview`), tudo o que o navegador mostra abre inline com o tipo da
     * categoria (texto como texto puro, HTML vindo da origem do bucket); fora dele, só imagens, vídeos e PDF.
     * `$download` força o download de qualquer arquivo.
     */
    public function temporaryUrl(CardAttachment $attachment, bool $preview = false, bool $download = false): string
    {
        $type = (self::IMAGES + self::INLINE)[$attachment->extension()] ?? null;
        if ($preview) {
            $category = $this->preview($attachment);
            $type = $category === AttachmentPreview::None ? null : $category->contentType(null, $attachment->extension());
        }
        $fallback = str_replace(['%', '/', '\\'], '-', Str::ascii($attachment->name));
        $name = str_replace(['/', '\\'], '-', $attachment->name);

        return Storage::disk('attachments')->temporaryUrl($attachment->path, now()->addMinutes(5), [
            'ResponseContentType' => $type ?? 'application/octet-stream',
            'ResponseContentDisposition' => HeaderUtils::makeDisposition($type === null || $download ? 'attachment' : 'inline', $name, $fallback),
        ]);
    }

    /** Os anexos dos cards não guardam o tipo detectado: a categoria vem da extensão. */
    public function preview(CardAttachment $attachment): AttachmentPreview
    {
        return AttachmentPreview::fromFile(null, $attachment->extension());
    }
}
