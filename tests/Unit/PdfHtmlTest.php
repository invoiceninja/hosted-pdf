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

    public function test_unsupported_sources_and_invalid_data_use_placeholders_without_network_io(): void
    {
        $client = new MockHttpClient();
        $images = new InlineImages(new RemoteImage($client));
        foreach ([
            'http://example.com/logo.png', 'https://127.0.0.1/image.png',
            'https://example.com:8443/logo.png', '/relative.png',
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
