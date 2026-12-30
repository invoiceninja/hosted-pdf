<?php

namespace App\Services\Pdf;

use Closure;
use Dom\Comment;
use Dom\Element;
use Dom\Text;
use Dom\XMLDocument;
use DOMException;

final readonly class StaticSvg
{
    private const MAX_BYTES = 512 * 1024;
    private const NAMESPACE_URI = 'http://www.w3.org/2000/svg';
    private const XLINK_URI = 'http://www.w3.org/1999/xlink';
    private const PNG_PREFIX = 'data:image/png;base64,';
    private const ELEMENTS = [
        'g', 'defs', 'title', 'desc', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'linearGradient', 'radialGradient', 'stop', 'image',
    ];
    private const ATTRIBUTES = [
        'version', 'id', 'class', 'xml:space', 'viewBox', 'preserveAspectRatio', 'width', 'height',
        'x', 'y', 'dx', 'dy', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'd', 'points',
        'pathLength', 'fx', 'fy', 'fr', 'gradientUnits', 'spreadMethod', 'offset',
    ];
    private const PRESENTATION = [
        'color', 'fill', 'fill-rule', 'fill-opacity', 'opacity', 'stroke', 'stroke-width', 'stroke-linecap',
        'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity',
        'stop-color', 'stop-opacity', 'shape-rendering', 'vector-effect', 'font-family', 'font-size',
        'font-style', 'font-weight', 'text-anchor', 'dominant-baseline', 'letter-spacing',
    ];

    private function __construct(public string $xml, public int $width, public int $height) {}

    /** @param Closure(string): ?string $normalizePng */
    public static function parse(string $bytes, Closure $normalizePng): ?self
    {
        // Reject DTDs and processing instructions before parsing, including on older libxml.
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES || !mb_check_encoding($bytes, 'UTF-8') || str_contains($bytes, "\0")
            || preg_match('~<!DOCTYPE|<\?(?!xml\s)~i', $bytes)) {
            return null;
        }

        $options = LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING;
        if (defined('LIBXML_NO_XXE')) {
            $options |= LIBXML_NO_XXE;
        }
        try {
            $doc = XMLDocument::createFromString($bytes, $options, 'UTF-8');
        } catch (DOMException) {
            return null;
        }

        $root = $doc->documentElement;
        if (!$root || $doc->doctype || $root->tagName !== 'svg' || $doc->getElementsByTagName('*')->length > 4096) {
            return null;
        }

        // Swiss QR bills embed the cross as a PNG. Remove exactly one source before
        // validation so any other href, including a conflicting xlink:href, is rejected.
        $images = $doc->getElementsByTagName('image');
        $logo = $images->item(0);
        $href = $logo?->getAttributeNode('href') ?? $logo?->getAttributeNodeNS(self::XLINK_URI, 'href');
        if ($logo) {
            if ($images->length > 1 || $logo->childElementCount || !$href || !str_starts_with($href->value, self::PNG_PREFIX)) {
                return null;
            }
            $logo->removeAttributeNode($href);
        }

        $dimensions = self::dimensions($root);
        if (!$dimensions || !self::validElement($root, 1)) {
            return null;
        }

        if ($logo) {
            $png = base64_decode(substr($href->value, strlen(self::PNG_PREFIX)), true);
            if (!$png || !($uri = $normalizePng($png))) {
                return null;
            }
            $logo->setAttribute('href', $uri);
        }
        $xml = $doc->saveXml($root);

        return $xml && strlen($xml) <= self::MAX_BYTES ? new self($xml, ...$dimensions) : null;
    }

    private static function validElement(Element $element, int $depth): bool
    {
        if ($depth > 32 || $element->namespaceURI !== self::NAMESPACE_URI
            || ($depth > 1 && !in_array($element->tagName, self::ELEMENTS, true))) {
            return false;
        }

        foreach ($element->attributes as $attribute) {
            $value = trim($attribute->value);
            $valid = match ($attribute->name) {
                'xmlns' => $value === self::NAMESPACE_URI,
                'xmlns:xlink' => $value === self::XLINK_URI,
                'transform', 'gradientTransform' => preg_match('~\A(?:(?:matrix|translate|scale|rotate|skewX|skewY)\([0-9eE.,%+\s-]+\)[,\s]*)+\z~', $value),
                'style' => self::validStyle($value),
                default => (in_array($attribute->name, self::ATTRIBUTES, true)
                    || in_array($attribute->name, self::PRESENTATION, true)) && self::validValue($attribute->name, $value),
            };
            if (!$valid) {
                return false;
            }
        }

        foreach ($element->childNodes as $child) {
            if ($child instanceof Text || $child instanceof Comment) {
                continue;
            }
            if (!$child instanceof Element || !self::validElement($child, $depth + 1)) {
                return false;
            }
        }

        return true;
    }

    private static function validStyle(string $style): bool
    {
        foreach (explode(';', $style) as $declaration) {
            if (trim($declaration) === '') {
                continue;
            }
            $parts = explode(':', $declaration, 2);
            $name = trim($parts[0]);
            if (!isset($parts[1]) || !in_array($name, self::PRESENTATION, true) || !self::validValue($name, trim($parts[1]))) {
                return false;
            }
        }

        return true;
    }

    private static function validValue(string $name, string $value): bool
    {
        // No CSS escapes, comments or arbitrary functions. Paint can reference a local gradient.
        return preg_match('~\A[a-zA-Z0-9_#.,%+\s-]*\z~', $value)
            || (in_array($name, ['fill', 'stroke'], true) && preg_match('~\Aurl\(#[\w.-]+\)\z~', $value))
            || (in_array($name, ['fill', 'stroke', 'color', 'stop-color'], true)
                && preg_match('~\A(?:rgb|hsl)a?\([0-9.,%+\s-]+\)\z~i', $value));
    }

    /** @return array{int, int}|null */
    private static function dimensions(Element $root): ?array
    {
        $width = self::length($root->getAttribute('width'));
        $height = self::length($root->getAttribute('height'));
        $viewBox = $root->getAttribute('viewBox');
        if ($viewBox !== null) {
            $box = preg_split('/[\s,]+/', trim($viewBox), 5);
            if (!$box || count($box) !== 4 || !array_all($box, static fn ($n) => is_numeric($n) && is_finite((float) $n))) {
                return null;
            }
            $boxWidth = (float) $box[2];
            $boxHeight = (float) $box[3];
            if ($boxWidth <= 0 || $boxHeight <= 0) {
                return null;
            }

            // Estimate missing dimensions from the viewBox and its aspect ratio.
            $scale = match (true) {
                $width !== null => $width / $boxWidth,
                $height !== null => $height / $boxHeight,
                default => 1,
            };
            $width ??= $boxWidth * $scale;
            $height ??= $boxHeight * $scale;
        }

        $width ??= 300;
        $height ??= 150;
        if ($width <= 0 || $width > 8192 || $height <= 0 || $height > 8192) {
            return null;
        }

        return [(int) ceil($width), (int) ceil($height)];
    }

    private static function length(?string $value): ?float
    {
        $value = trim($value ?? '100%');
        if ($value === '100%') {
            return null;
        }

        return preg_match('/\A(\d*\.?\d+)(?:px)?\z/', $value, $match) ? (float) $match[1] : 0;
    }
}
