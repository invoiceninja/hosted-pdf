<?php

namespace Tests\Feature;

use App\Services\Pdf\RemoteImage;
use Beganovich\Snappdf\Snappdf;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\TestCase;
use Turbo124\Beacon\Jobs\CreateMetric;

class PdfTest extends TestCase
{
    private const PDF = "%PDF-1.7\n\x00\xff\n%%EOF";

    private function fakeRenderer(): Snappdf
    {
        $renderer = $this->createPartialMock(Snappdf::class, ['generate']);
        $renderer->expects($this->once())->method('generate')->willReturn(self::PDF);
        $this->app->instance(Snappdf::class, $renderer);

        return $renderer;
    }

    public function test_html_returns_binary_pdf_and_queues_a_metric(): void
    {
        Queue::fake();
        config(['beacon.enabled' => true, 'beacon.api_key' => 'test']);
        $renderer = $this->fakeRenderer();

        $this->postJson('/api', ['html' => '<p>Invoice</p>'])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename="ninja.pdf"')
            ->assertContent(self::PDF);

        $this->assertStringContainsString('<p>Invoice</p>', $renderer->getHtml());
        Queue::assertPushed(CreateMetric::class, 1);
    }

    public function test_chrome_receives_only_the_resolved_image(): void
    {
        $renderer = $this->fakeRenderer();
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        $client = new MockHttpClient(new MockResponse($gif, ['response_headers' => ['Content-Type: image/gif']]));
        $this->app->instance(RemoteImage::class, new RemoteImage($client));

        $this->postJson('/api', ['html' => '<img src="https://assets.example.com/logo.gif">'])->assertOk();

        $this->assertSame(1, $client->getRequestsCount());
        $this->assertStringContainsString('<img src="data:image/png;base64,', $renderer->getHtml());
        $this->assertStringNotContainsString('assets.example.com', $renderer->getHtml());
        $this->assertStringContainsString('Content-Security-Policy', $renderer->getHtml());
    }

    public function test_url_rendering_is_retired(): void
    {
        $this->postJson('/api/html', ['url' => 'https://example.com/invoice'])->assertNotFound();
    }

    public function test_invalid_inputs_are_rejected_before_rendering(): void
    {
        $this->postJson('/api', [])->assertUnprocessable()->assertJsonValidationErrors('html');
    }

    public function test_chrome_can_render_html_when_configured(): void
    {
        if (!config('services.snappdf.path')) {
            $this->markTestSkipped('Set SNAPPDF_EXECUTABLE_PATH to test Chrome.');
        }

        $response = $this->postJson('/api', ['html' => '<h1>Invoice 123</h1>'])->assertOk();
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringEndsWith('%%EOF', trim($response->getContent()));
    }
}
