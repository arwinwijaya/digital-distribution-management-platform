<?php

namespace App\Rules;

use Closure;
use DOMDocument;
use DOMElement;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Accepts an uploaded SVG only when it is a passive drawing.
 *
 * An SVG is an active document: served from the application's own origin it can run script, and rendered server-side it
 * can make the renderer read local or remote resources. Anything that is not a plain drawing is rejected: scripts,
 * event handlers, animation (which can rewrite links), foreign/embedded objects, entity declarations and any reference
 * that is not a same-document `#id` or an inline raster `data:image/...;base64,` image. Non-SVG uploads pass through
 * (their type is checked by the other rules).
 */
class PassiveSvg implements ValidationRule
{
    private const FORBIDDEN_ELEMENTS = [
        'script', 'foreignobject', 'iframe', 'embed', 'object', 'audio', 'video', 'link', 'meta', 'handler', 'listener',
        'animate', 'animatetransform', 'animatemotion', 'animatecolor', 'set', 'discard',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $this->looksLikeSvg($value)) {
            return;
        }

        $content = (string) @file_get_contents($value->getRealPath());
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;

        if (preg_match('/<!ENTITY|<!DOCTYPE[^>]*\[/i', $content) || stripos($content, 'javascript:') !== false) {
            $fail('The :attribute SVG contains entity declarations or script links and cannot be accepted.');

            return;
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $loaded = $document->loadXML($content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $loaded ? $document->documentElement : null;
        if (! $root instanceof DOMElement || strtolower($root->localName) !== 'svg') {
            $fail('The :attribute must be a well-formed SVG image.');

            return;
        }

        if (! $this->isPassive($root)) {
            $fail('The :attribute SVG must be a plain drawing: scripts, event handlers, animation, embedded objects and external references are not allowed.');
        }
    }

    private function looksLikeSvg(UploadedFile $file): bool
    {
        return strtolower((string) $file->getClientOriginalExtension()) === 'svg'
            || str_contains(strtolower((string) $file->getMimeType()), 'svg')
            || str_contains(strtolower((string) $file->getClientMimeType()), 'svg');
    }

    private function isPassive(DOMElement $element): bool
    {
        if (in_array(strtolower($element->localName), self::FORBIDDEN_ELEMENTS, true)) {
            return false;
        }

        foreach ($element->attributes as $attribute) {
            $name = strtolower($attribute->nodeName);
            $local = strtolower($attribute->localName ?? $name);
            $text = trim((string) $attribute->value);

            if (str_starts_with($local, 'on')) {
                return false;
            }
            if ($local === 'href' && ! $this->safeReference($text)) {
                return false;
            }
            if (($local === 'style' || $this->isPaintReference($local)) && ! $this->safeCss($text)) {
                return false;
            }
        }

        if (strtolower($element->localName) === 'style' && ! $this->safeCss($element->textContent)) {
            return false;
        }

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && ! $this->isPassive($child)) {
                return false;
            }
        }

        return true;
    }

    private function safeReference(string $value): bool
    {
        return str_starts_with($value, '#')
            || (bool) preg_match('#^data:image/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=\s]*$#i', $value);
    }

    private function isPaintReference(string $name): bool
    {
        return in_array($name, ['fill', 'stroke', 'filter', 'mask', 'clip-path', 'marker-start', 'marker-mid', 'marker-end'], true);
    }

    /** CSS may only reference same-document ids; no imports, remote urls, expressions or scripts. */
    private function safeCss(string $css): bool
    {
        if (preg_match('/@import|expression\s*\(|behavior\s*:|-moz-binding|javascript:/i', $css)) {
            return false;
        }
        if (preg_match_all('/url\s*\(\s*([\'"]?)(.*?)\1\s*\)/i', $css, $matches)) {
            foreach ($matches[2] as $target) {
                if (! str_starts_with(trim($target), '#')) {
                    return false;
                }
            }
        }

        return true;
    }
}
