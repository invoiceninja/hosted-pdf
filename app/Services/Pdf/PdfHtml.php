<?php

namespace App\Services\Pdf;

use Dom\HTMLDocument;
use Illuminate\Validation\ValidationException;

final class PdfHtml
{
    private const POLICY = "default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src data:; base-uri 'none'; form-action 'none'";

    public function __construct(private readonly RemoteImage $remote) {}

    public function prepare(string $html): string
    {
        if (strlen($html) > 12 * 1024 * 1024 || !mb_check_encoding($html, 'UTF-8')) {
            throw ValidationException::withMessages(['html' => 'Provide UTF-8 HTML up to 12 MiB.']);
        }

        // Keep budgets and image data local to one document, including under Octane.
        $images = new InlineImages($this->remote);
        $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        foreach ($doc->querySelectorAll('script, iframe, frame, object, embed, base, link, meta, source, video, audio, template, noscript, foreignObject, animate, set, animateTransform') as $node) {
            $node->remove();
        }

        foreach ($doc->querySelectorAll('*') as $node) {
            $tag = strtolower($node->localName);
            $source = match ($tag) {
                'img' => $node->getAttribute('src'),
                'image' => $node->getAttribute('href') ?? $node->getAttribute('xlink:href'),
                default => null,
            };

            foreach ($node->getAttributeNames() as $attribute) {
                $name = strtolower($attribute);
                if (str_starts_with($name, 'on') || in_array($name, ['src', 'srcset', 'srcdoc', 'poster', 'ping', 'loading', 'action', 'formaction'], true)) {
                    $node->removeAttribute($attribute);
                } elseif ($name === 'href' || $name === 'xlink:href') {
                    $href = trim((string) $node->getAttribute($attribute));
                    if (!str_starts_with($href, '#') && !($tag === 'a' && preg_match('~^(?:https?://|mailto:|tel:)~i', $href))) {
                        $node->removeAttribute($attribute);
                    }
                } elseif ($name === 'background') {
                    $node->setAttribute($attribute, $images->resolve((string) $node->getAttribute($attribute)));
                }
            }

            if ($source !== null) {
                $node->setAttribute($tag === 'img' ? 'src' : 'href', $images->resolve($source));
            }
            if ($node->hasAttribute('style')) {
                $node->setAttribute('style', $this->inlineCss((string) $node->getAttribute('style'), $images));
            }
            if ($tag === 'style') {
                $node->textContent = $this->inlineCss($node->textContent, $images);
            }
        }

        // Place the policy before any user content. Unhandled CSS cannot load external resources.
        $policy = $doc->createElement('meta');
        $policy->setAttribute('http-equiv', 'Content-Security-Policy');
        $policy->setAttribute('content', self::POLICY);
        $charset = $doc->createElement('meta');
        $charset->setAttribute('charset', 'utf-8');
        $doc->head->prepend($charset, $policy);

        return $doc->saveHtml();
    }

    private function inlineCss(string $css, InlineImages $images): string
    {
        return preg_replace_callback(
            '~url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'()]+))\s*\)~i',
            static function (array $match) use ($images): string {
                $url = $match[1] ?: ($match[2] ?? '') ?: ($match[3] ?? '');
                if (str_starts_with($url, '#') || str_starts_with($url, 'data:font/')) {
                    return $match[0];
                }

                return 'url("'.$images->resolve($url).'")';
            },
            $css,
        ) ?? '';
    }
}
