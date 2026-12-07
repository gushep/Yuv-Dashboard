<?php

namespace App\Services;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * Limpa o HTML da descrição rica das tasks com uma lista do que é permitido: só formatação de texto, listas, links
 * http/https/mailto, código, citações, títulos, tabelas simples e imagens embutidas (data:) ou anexos do próprio
 * Metrics. Scripts, estilos, iframes, eventos on*, javascript: e qualquer outro atributo saem. Tags desconhecidas
 * somem mas o texto delas fica. Usa o parser HTML5 nativo do PHP (Dom\HTMLDocument), sem dependência nova.
 */
class RichTextSanitizer
{
    /** Tags permitidas e os atributos que cada uma pode manter (os valores ainda passam pela validação abaixo). */
    private const ALLOWED = [
        'p' => [], 'br' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [],
        'ul' => [], 'ol' => [], 'li' => [], 'a' => ['href'], 'code' => [], 'pre' => [], 'blockquote' => [],
        'h1' => [], 'h2' => [], 'h3' => [], 'h4' => [], 'img' => ['src', 'alt'],
        'table' => [], 'thead' => [], 'tbody' => [], 'tr' => [], 'th' => ['colspan', 'rowspan'], 'td' => ['colspan', 'rowspan'],
    ];

    /** Tags removidas junto com todo o conteúdo (código, mídia embutida e controles de formulário). */
    private const DROPPED = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'template', 'noscript', 'svg', 'math',
        'textarea', 'select', 'option', 'button', 'input', 'title', 'meta', 'link', 'base', 'head', 'audio', 'video', 'source', 'canvas',
    ];

    /** Imagem embutida aceita: só formatos de bitmap em base64 (SVG fica de fora). */
    private const DATA_IMAGE = '~^data:image/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=\s]+$~i';

    /** Endereço relativo de um anexo do próprio Metrics, servido pela rota de anexos das tasks. */
    public const ATTACHMENT_SRC = '~^/api/task-attachments/\d{1,20}$~';

    /** HTML limpo, ou null quando não sobra conteúdo. */
    public function clean(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }

        $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR, 'UTF-8');
        $body = $document->body;
        if ($body === null) {
            return null;
        }
        $this->cleanChildren($body);
        $clean = trim($body->innerHTML);
        $hasText = trim(html_entity_decode(strip_tags($clean), ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== '';

        return $hasText || str_contains($clean, '<img') ? $clean : null;
    }

    private function cleanChildren(Node $parent): void
    {
        foreach (iterator_to_array($parent->childNodes) as $child) {
            if ($child instanceof Element) {
                $this->cleanElement($child);
            } elseif (! $child instanceof Text) {
                $child->remove();
            }
        }
    }

    private function cleanElement(Element $element): void
    {
        $tag = strtolower($element->localName);
        if (in_array($tag, self::DROPPED, true)) {
            $element->remove();

            return;
        }

        $this->cleanChildren($element);

        if (! array_key_exists($tag, self::ALLOWED)) {
            $element->replaceWith(...iterator_to_array($element->childNodes));

            return;
        }

        foreach ($element->getAttributeNames() as $name) {
            if (! in_array(strtolower($name), self::ALLOWED[$tag], true)) {
                $element->removeAttribute($name);
            }
        }

        match ($tag) {
            'a' => $this->cleanLink($element),
            'img' => $this->cleanImage($element),
            'td', 'th' => $this->cleanSpans($element),
            default => null,
        };
    }

    /** Link só com http, https ou mailto, abrindo em outra aba sem dar acesso à página de origem. Sem endereço válido, fica só o texto. */
    private function cleanLink(Element $link): void
    {
        $href = $this->trimUrl((string) $link->getAttribute('href'));
        if ($href === null || preg_match('~^(https?://[^\s/?#]+|mailto:\S)~i', $href) !== 1) {
            $link->replaceWith(...iterator_to_array($link->childNodes));

            return;
        }
        $link->setAttribute('href', $href);
        $link->setAttribute('target', '_blank');
        $link->setAttribute('rel', 'noopener noreferrer');
    }

    /** Imagem só embutida (data: de bitmap) ou anexo do próprio Metrics; qualquer outra origem sai. */
    private function cleanImage(Element $image): void
    {
        $src = $this->trimUrl((string) $image->getAttribute('src'));
        if ($src === null || (preg_match(self::DATA_IMAGE, $src) !== 1 && preg_match(self::ATTACHMENT_SRC, $src) !== 1)) {
            $image->remove();

            return;
        }
        $image->setAttribute('src', $src);
    }

    private function cleanSpans(Element $cell): void
    {
        foreach (['colspan', 'rowspan'] as $name) {
            $value = $cell->getAttribute($name);
            if ($value !== null && (! ctype_digit($value) || (int) $value < 1 || (int) $value > 100)) {
                $cell->removeAttribute($name);
            }
        }
    }

    /** Tira espaços das pontas e recusa endereços com caracteres de controle no meio (truque comum para esconder "javascript:"). */
    private function trimUrl(string $url): ?string
    {
        $url = trim($url, "\x00..\x20");
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return null;
        }

        return $url;
    }
}
