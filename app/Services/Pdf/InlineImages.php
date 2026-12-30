<?php

namespace App\Services\Pdf;

final class InlineImages
{
    public const PLACEHOLDER = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    /** @var array<string, string> */
    private array $resolved = [];
    private int $remainingBytes = 12 * 1024 * 1024;
    private int $remainingPixels = 24_000_000;
    private readonly float $deadline;

    public function __construct(private readonly RemoteImage $remote)
    {
        $this->deadline = microtime(true) + 8;
    }

    public function resolve(string $source): string
    {
        $source = trim($source);
        if ($source === '' || $this->remainingBytes <= 0) {
            return self::PLACEHOLDER;
        }

        $key = hash('sha256', $source);
        if (!isset($this->resolved[$key])) {
            if (count($this->resolved) >= 64) {
                return self::PLACEHOLDER;
            }
            $this->resolved[$key] = $this->normalize($source) ?? self::PLACEHOLDER;
        }

        $uri = $this->resolved[$key];
        // Repeated logos are downloaded once but each copy expands the final HTML.
        $this->remainingBytes -= strlen($uri);

        return $this->remainingBytes >= 0 ? $uri : self::PLACEHOLDER;
    }

    private function normalize(string $source): ?string
    {
        if (preg_match('~^data:(image/(?:png|jpeg|jpg|gif|webp|svg\+xml));base64,~i', $source, $matches)) {
            $mime = strtolower($matches[1]);
            $bytes = base64_decode(substr($source, strlen($matches[0])), true);
            if (!$bytes || strlen($bytes) > RemoteImage::MAX_BYTES) {
                return null;
            }

            // Only embedded SVGs are eligible. Remote images must still decode as raster data.
            if ($mime === 'image/svg+xml') {
                $svg = StaticSvg::parse($bytes, fn (string $png) => $this->normalizeRaster('image/png', $png));
                if (!$svg || !$this->reservePixels($svg->width, $svg->height)) {
                    return null;
                }

                return 'data:image/svg+xml;base64,'.base64_encode($svg->xml);
            }
        } else {
            $time = $this->deadline - microtime(true);
            if ($time <= 0 || !($result = $this->remote->download($source, min(3, $time)))) {
                return null;
            }
            [$mime, $bytes] = $result;
        }

        return $this->normalizeRaster($mime, $bytes);
    }

    private function normalizeRaster(string $mime, string $bytes): ?string
    {
        $info = @getimagesizefromstring($bytes);
        $mime = $mime === 'image/jpg' ? 'image/jpeg' : $mime;
        if (!$info || $info['mime'] !== $mime || !in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
            return null;
        }

        if (!$this->reservePixels($info[0], $info[1])) {
            return null;
        }

        // Decode and write a single raster frame without embedded metadata.
        $image = @imagecreatefromstring($bytes);
        if (!$image) {
            return null;
        }
        imagesavealpha($image, true);
        ob_start();
        try {
            $jpeg = $mime === 'image/jpeg';
            $ok = $jpeg ? imagejpeg($image, null, 92) : imagepng($image);
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        if (!$ok || !$output || strlen($output) > RemoteImage::MAX_BYTES) {
            return null;
        }

        return 'data:'.($jpeg ? 'image/jpeg' : 'image/png').';base64,'.base64_encode($output);
    }

    private function reservePixels(int $width, int $height): bool
    {
        $pixels = $width * $height;
        if ($pixels < 1 || $pixels > min(6_000_000, $this->remainingPixels)) {
            return false;
        }
        $this->remainingPixels -= $pixels;

        return true;
    }
}
