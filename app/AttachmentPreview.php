<?php

namespace App;

/**
 * Como o visualizador de anexos mostra um arquivo na tela. Vale o tipo detectado pelo conteúdo quando ele é específico;
 * a extensão decide quando o tipo é genérico (texto puro, binário ou ausente, como nos anexos dos cards).
 */
enum AttachmentPreview: string
{
    case Image = 'image';
    case Pdf = 'pdf';
    case Video = 'video';
    case Audio = 'audio';
    case Text = 'text';
    case Html = 'html';
    case None = 'none';

    /** @var array<string, string> */
    private const IMAGES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp', 'svg' => 'image/svg+xml'];

    /** @var array<string, string> */
    private const VIDEOS = ['mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime', 'ogv' => 'video/ogg'];

    /** @var array<string, string> */
    private const AUDIOS = ['mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'flac' => 'audio/flac'];

    /** @var list<string> */
    private const TEXTS = ['txt', 'text', 'csv', 'tsv', 'json', 'md', 'markdown', 'log', 'xml', 'yml', 'yaml', 'ini', 'conf', 'sql', 'js', 'ts', 'css', 'php', 'py', 'sh', 'java', 'go', 'rb', 'cs', 'c', 'h', 'cpp', 'kt', 'swift', 'diff', 'patch'];

    /** @var list<string> */
    private const TEXT_MIMES = ['application/json', 'application/xml', 'application/x-ndjson', 'application/javascript', 'application/x-yaml', 'application/yaml', 'application/sql', 'application/csv'];

    /** @var list<string> */
    private const GENERIC_MIMES = ['', 'application/octet-stream', 'text/plain'];

    public static function fromFile(?string $mime, string $extension): self
    {
        $mime = self::normalizedMime($mime);
        $extension = strtolower($extension);
        $byExtension = self::fromExtension($extension);
        $byMime = self::fromMime($mime);

        if (in_array($mime, self::GENERIC_MIMES, true)) {
            // Texto puro só vira outra coisa quando a extensão diz que é HTML ou SVG; binário genérico segue a extensão.
            if ($mime === 'text/plain') {
                return $byExtension === self::Html || $extension === 'svg' ? $byExtension : self::Text;
            }

            return $byExtension;
        }

        return $byMime === self::Html && $byExtension === self::Text ? self::Text : $byMime;
    }

    /**
     * Content-Type com que o arquivo é servido no visualizador: texto sempre como texto puro em UTF-8, para nunca ser
     * interpretado pelo navegador.
     */
    public function contentType(?string $mime, string $extension): string
    {
        $mime = self::normalizedMime($mime);
        $extension = strtolower($extension);

        return match ($this) {
            self::Image => $extension === 'svg' || $mime === 'image/svg+xml' ? 'image/svg+xml' : (str_starts_with($mime, 'image/') ? $mime : (self::IMAGES[$extension] ?? 'application/octet-stream')),
            self::Pdf => 'application/pdf',
            self::Video => str_starts_with($mime, 'video/') ? $mime : (self::VIDEOS[$extension] ?? 'application/octet-stream'),
            self::Audio => str_starts_with($mime, 'audio/') ? $mime : (self::AUDIOS[$extension] ?? 'application/octet-stream'),
            self::Text => 'text/plain; charset=utf-8',
            self::Html => 'text/html',
            self::None => 'application/octet-stream',
        };
    }

    private static function fromExtension(string $extension): self
    {
        return match (true) {
            isset(self::IMAGES[$extension]) => self::Image,
            $extension === 'pdf' => self::Pdf,
            isset(self::VIDEOS[$extension]) => self::Video,
            isset(self::AUDIOS[$extension]) => self::Audio,
            in_array($extension, ['html', 'htm'], true) => self::Html,
            in_array($extension, self::TEXTS, true) => self::Text,
            default => self::None,
        };
    }

    private static function fromMime(string $mime): self
    {
        return match (true) {
            in_array($mime, self::IMAGES, true) => self::Image,
            $mime === 'application/pdf' => self::Pdf,
            str_starts_with($mime, 'video/') => self::Video,
            str_starts_with($mime, 'audio/') => self::Audio,
            in_array($mime, ['text/html', 'application/xhtml+xml'], true) => self::Html,
            str_starts_with($mime, 'text/') || in_array($mime, self::TEXT_MIMES, true) => self::Text,
            default => self::None,
        };
    }

    private static function normalizedMime(?string $mime): string
    {
        return strtolower(trim(explode(';', (string) $mime)[0]));
    }
}
