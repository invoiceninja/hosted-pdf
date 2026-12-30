<?php

namespace Tests\Unit;

use App\Services\Pdf\InlineImages;
use App\Services\Pdf\PdfHtml;
use App\Services\Pdf\RemoteImage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class PdfHtmlTest extends TestCase
{
    private function png(): string
    {
        $image = imagecreatetruecolor(4, 3);
        ob_start();
        imagepng($image);

        return ob_get_clean();
    }

    public function test_resolves_repeated_images_once_across_markup_and_css(): void
    {
        $url = 'https://assets.example.com/logo.png';
        $png = $this->png();
        $client = new MockHttpClient(function ($method, $requested, $options) use ($url, $png) {
            $this->assertSame('GET', $method);
            $this->assertSame($url, $requested);
            $this->assertSame(0, $options['max_redirects']);
            $this->assertSame('*', $options['no_proxy']);

            return new MockResponse($png, ['response_headers' => ['Content-Type: image/png']]);
        });
        $document = new PdfHtml(new RemoteImage($client));
        $html = $document->prepare(<<<HTML
            <style>.logo {background-image: url("$url")}</style>
            <img src="$url" srcset="other.png 2x" loading="lazy">
            <div style="background: url('$url')"></div>
            <svg><image xlink:href="$url"/></svg>
            <table background="$url"></table>
            HTML);

        $this->assertSame(1, $client->getRequestsCount());
        $this->assertSame(5, substr_count($html, 'data:image/png;base64,'));
        $this->assertStringNotContainsString($url, $html);
        $this->assertStringNotContainsString('srcset', $html);
        $this->assertStringNotContainsString('loading=', $html);
        $document->prepare('<img src="'.$url.'">');
        $this->assertSame(2, $client->getRequestsCount());
    }

    public function test_inline_images_are_decoded_and_reencoded_and_links_are_preserved(): void
    {
        $source = base64_encode($this->png().'discarded metadata');
        $client = new MockHttpClient();
        $html = (new PdfHtml(new RemoteImage($client)))->prepare(<<<HTML
            <img src="data:image/png;base64,$source">
            <a href="https://example.com/pay">Pay invoice</a>
            <p>localhost &amp; café</p>
            HTML);

        $this->assertSame(0, $client->getRequestsCount());
        $this->assertStringContainsString('data:image/png;base64,', $html);
        $this->assertStringNotContainsString($source, $html);
        $this->assertStringContainsString('href="https://example.com/pay"', $html);
        $this->assertStringContainsString('localhost &amp; café', $html);
    }

    public function test_static_svg_is_preserved_as_an_embedded_vector_image(): void
    {
        $svg = <<<'SVG'
            <?xml version="1.0" encoding="UTF-8"?>
            <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 32 32">
                <defs><linearGradient id="ink"><stop offset="0" stop-color="#123456"/></linearGradient></defs>
                <rect width="100%" height="100%" fill="white"/>
                <g transform="translate(4, 4)" style="fill: url(#ink); stroke: none;">
                    <path d="M0 0h24v24H0Z" fill-rule="evenodd"/>
                </g>
            </svg>
            SVG;
        $client = new MockHttpClient();
        $html = (new PdfHtml(new RemoteImage($client)))->prepare('<img src="data:image/svg+xml;base64,'.base64_encode($svg).'">');

        $this->assertSame(0, $client->getRequestsCount());
        $this->assertStringNotContainsString('<svg', $html);
        $this->assertSame(1, preg_match('~<img src="data:image/svg\+xml;base64,([^"]+)">~', $html, $match));
        $image = base64_decode($match[1], true);
        $this->assertStringStartsWith('<svg ', $image);
        $this->assertStringContainsString('url(#ink)', $image);
        $this->assertStringContainsString('<path d="M0 0h24v24H0Z"', $image);
    }

    public function test_swiss_qr_svg_preserves_the_code_and_reencodes_the_png_cross(): void
    {
        $client = new MockHttpClient();
        $document = new PdfHtml(new RemoteImage($client));
        $png = base64_encode($this->png().'discarded metadata');
        foreach (['xlink:href', 'href'] as $attribute) {
            // Reduced version of the SVG emitted by sprain/swiss-qr-bill and Endroid.
            $svg = <<<SVG
                <?xml version="1.0"?>
                <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" version="1.1" width="551px" height="551px" viewBox="0 0 551 551">
                    <rect x="0" y="0" width="551" height="551" fill="#ffffff" fill-opacity="1"/>
                    <path fill="#000000" fill-opacity="1" d="M0,0L133,0L133,19L0,19Z"/>
                    <image x="234" y="234" width="83" height="83" preserveAspectRatio="none" $attribute="data:image/png;base64,$png"/>
                </svg>
                SVG;
            $html = $document->prepare('<img src="data:image/svg+xml;base64,'.base64_encode($svg).'" id="qr-bill-swiss-qr-image">');
            $this->assertSame(1, preg_match('~src="data:image/svg\+xml;base64,([^"]+)"~', $html, $match));
            $output = \Dom\XMLDocument::createFromString(base64_decode($match[1], true));
            $this->assertSame('M0,0L133,0L133,19L0,19Z', $output->querySelector('path')->getAttribute('d'));
            $logo = $output->querySelector('image');
            $this->assertSame('234', $logo->getAttribute('x'));
            $this->assertSame('83', $logo->getAttribute('width'));
            $uri = $logo->getAttribute('href');
            $this->assertStringStartsWith('data:image/png;base64,', $uri);
            $bytes = base64_decode(explode(',', $uri)[1], true);
            $this->assertStringNotContainsString('discarded metadata', $bytes);
            $this->assertSame([4, 3], array_slice(getimagesizefromstring($bytes), 0, 2));
            $this->assertFalse($logo->hasAttribute('xlink:href'));
        }
        $this->assertSame(0, $client->getRequestsCount());
    }

    public function test_embedded_svg_images_must_be_a_single_valid_inline_png(): void
    {
        $client = new MockHttpClient();
        $images = new InlineImages(new RemoteImage($client));
        $png = 'data:image/png;base64,'.base64_encode($this->png());
        $svg = base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><rect/></svg>');
        foreach ([
            '<image/>',
            '<image xlink:href="https://assets.example.com/logo.png"/>',
            '<image href="data:image/png;base64,???"/>',
            '<image href="data:image/png;base64,'.$svg.'"/>',
            '<image href="data:image/svg+xml;base64,'.$svg.'"/>',
            '<image href="'.$png.'" xlink:href="https://assets.example.com/logo.png"/>',
            '<image href="'.$png.'" onload="unused()"/>',
            '<image href="'.$png.'"/><image href="'.$png.'"/>',
        ] as $element) {
            $xml = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink">'.$element.'</svg>';
            $this->assertSame(InlineImages::PLACEHOLDER, $images->resolve('data:image/svg+xml;base64,'.base64_encode($xml)), $element);
        }
        $this->assertSame(0, $client->getRequestsCount());
    }

    public function test_embedded_png_and_vector_dimensions_share_the_document_pixel_budget(): void
    {
        $images = new InlineImages(new RemoteImage());
        $logo = '<image href="data:image/png;base64,'.base64_encode($this->png()).'"/>';
        foreach (['red', 'green', 'blue', 'black'] as $color) {
            $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="3000" height="2000" fill="'.$color.'">'.$logo.'</svg>';
            $uri = $images->resolve('data:image/svg+xml;base64,'.base64_encode($svg));
            if ($color === 'black') {
                $this->assertSame(InlineImages::PLACEHOLDER, $uri);
            } else {
                $this->assertStringStartsWith('data:image/svg+xml;base64,', $uri);
            }
        }
    }

    public function test_invalid_or_unsupported_svg_uses_the_placeholder_without_fetching_resources(): void
    {
        $client = new MockHttpClient();
        $images = new InlineImages(new RemoteImage($client));
        $open = '<svg xmlns="http://www.w3.org/2000/svg"';
        foreach ([
            'wrong MIME type' => $this->png(),
            'wrong root' => '<html/>',
            'wrong namespace' => '<svg xmlns="urn:other"/>',
            'malformed XML' => $open.'><path></svg>',
            'doctype' => '<!DOCTYPE svg>'.$open.'/>',
            'processing instruction' => '<?xml-stylesheet href="style.css"?>'.$open.'/>',
            'event handler' => $open.' onload="unused()"/>',
            'nested script' => $open.'><g><script/></g></svg>',
            'foreign content' => $open.'><foreignObject/></svg>',
            'animation' => $open.'><animate/></svg>',
            'reuse' => $open.'><use href="#shape"/></svg>',
            'image' => $open.'><image href="https://assets.example.com/logo.png"/></svg>',
            'stylesheet' => $open.'><style>path {fill: red}</style></svg>',
            'external paint' => $open.'><path fill="url(https://assets.example.com/ink.svg)"/></svg>',
            'external style' => $open.'><rect style="fill: red; background: url(other.png)"/></svg>',
            'external gradient' => $open.'><linearGradient href="other.svg"/></svg>',
            'invalid units' => $open.' width="20em"/>',
            'invalid viewBox' => $open.' viewBox="0 0 0 10"/>',
            'oversized dimensions' => $open.' width="3000" height="3000"/>',
            'oversized viewBox' => $open.' viewBox="0 0 4000 2000"/>',
            'inferred height' => $open.' width="100" viewBox="0 0 1 100"/>',
            'too many elements' => $open.'>'.str_repeat('<g/>', 4096).'</svg>',
            'too deeply nested' => $open.'>'.str_repeat('<g>', 33).str_repeat('</g>', 33).'</svg>',
            'too many bytes' => $open.'><desc>'.str_repeat('x', 512 * 1024).'</desc></svg>',
        ] as $case => $xml) {
            $source = 'data:image/svg+xml;base64,'.base64_encode($xml);
            $this->assertSame(InlineImages::PLACEHOLDER, $images->resolve($source), $case);
        }
        $this->assertSame(0, $client->getRequestsCount());
    }

    public function test_svg_dimensions_count_towards_the_document_image_budget_once_per_source(): void
    {
        $images = new InlineImages(new RemoteImage());
        foreach (['red', 'red', 'green', 'blue', 'black'] as $color) {
            $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="3000px" height="2000"><circle r="10" fill="'.$color.'"/></svg>';
            $this->assertStringStartsWith('data:image/svg+xml;base64,', $images->resolve('data:image/svg+xml;base64,'.base64_encode($svg)));
        }
        $this->assertSame(InlineImages::PLACEHOLDER, $images->resolve('data:image/png;base64,'.base64_encode($this->png())));
    }

    public function test_remote_svg_is_still_unsupported(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><circle r="10"/></svg>';
        $client = new MockHttpClient(new MockResponse($svg, ['response_headers' => ['Content-Type: image/svg+xml']]));
        $images = new InlineImages(new RemoteImage($client));

        $this->assertSame(InlineImages::PLACEHOLDER, $images->resolve('https://assets.example.com/logo.svg'));
    }

    public function test_unsupported_sources_and_invalid_data_use_placeholders_without_network_io(): void
    {
        $client = new MockHttpClient();
        $images = new InlineImages(new RemoteImage($client));
        foreach ([
            'http://example.com/logo.png', 'https://127.0.0.1/image.png',
            'https://example.com:8443/logo.png', '/relative.png',
            'data:image/svg+xml;base64,???', 'data:image/svg+xml,<svg/>',
            'data:image/png;base64,invalid', 'data:image/svg+xml;base64,PHN2Zy8+',
            'data:image/jpeg;base64,'.base64_encode($this->png()),
        ] as $source) {
            $this->assertSame(InlineImages::PLACEHOLDER, $images->resolve($source));
        }
        $this->assertSame(0, $client->getRequestsCount());
    }

    public function test_network_failures_redirects_wrong_types_and_large_responses_are_discarded(): void
    {
        $client = new MockHttpClient([
            new MockResponse('', ['error' => 'Unavailable']),
            new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://example.com/new']]),
            new MockResponse($this->png(), ['response_headers' => ['Content-Type: text/html']]),
            new MockResponse($this->png(), ['response_headers' => ['Content-Type: image/png', 'Content-Length: 6000000']]),
            new MockResponse($this->png().str_repeat('x', RemoteImage::MAX_BYTES), ['response_headers' => ['Content-Type: image/png']]),
        ]);
        $images = new InlineImages(new RemoteImage($client));
        for ($i = 0; $i < 5; ++$i) {
            $this->assertSame(InlineImages::PLACEHOLDER, $images->resolve("https://example.com/$i.png"));
        }
        $this->assertSame(5, $client->getRequestsCount());
    }

    public function test_restricts_browser_resources_before_user_content(): void
    {
        $html = (new PdfHtml(new RemoteImage()))->prepare(<<<HTML
            <meta http-equiv="refresh" content="10">
            <link rel="stylesheet" href="https://example.com/style.css">
            <style>p {color: blue}</style>
            <script>unused()</script><iframe></iframe><p onclick="unused()">Invoice</p>
            HTML);

        $this->assertStringContainsString("default-src 'none'; img-src data:", $html);
        $this->assertLessThan(strpos($html, '<style>'), strpos($html, 'Content-Security-Policy'));
        $this->assertStringContainsString('<p>Invoice</p>', $html);
        foreach (['<script', '<iframe', 'onclick', '<link', 'refresh'] as $removed) {
            $this->assertStringNotContainsString($removed, $html);
        }
    }
}
