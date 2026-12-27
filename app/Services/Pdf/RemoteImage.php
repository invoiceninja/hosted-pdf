<?php

namespace App\Services\Pdf;

use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class RemoteImage
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(
        private readonly HttpClientInterface $client = new NoPrivateNetworkHttpClient(new CurlHttpClient()),
    ) {}

    /** @return array{string, string}|null */
    public function download(string $url, float $timeout): ?array
    {
        if (strlen($url) > 4096 || !filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($url);
        $host = $parts['host'] ?? '';
        if (strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['port'] ?? 443) !== 443
            || isset($parts['user']) || isset($parts['pass']) || !str_contains($host, '.')
            || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }

        try {
            // The network guard resolves and pins the destination. A proxy would resolve it independently.
            $response = $this->client->request('GET', $url, [
                'max_redirects' => 0,
                'proxy' => '',
                'no_proxy' => '*',
                'headers' => ['Accept' => 'image/png,image/jpeg,image/gif,image/webp', 'Accept-Encoding' => 'identity'],
                'buffer' => false,
                'max_duration' => $timeout,
                'timeout' => $timeout,
            ]);
            if ($response->getStatusCode() !== 200) {
                return null;
            }

            $headers = $response->getHeaders();
            $mime = strtolower(trim(explode(';', $headers['content-type'][0] ?? '')[0]));
            if (!str_starts_with($mime, 'image/') || isset($headers['content-encoding'])
                || (int) ($headers['content-length'][0] ?? 0) > self::MAX_BYTES) {
                return null;
            }

            $bytes = '';
            foreach ($this->client->stream($response) as $chunk) {
                $bytes .= $chunk->getContent();
                if (strlen($bytes) > self::MAX_BYTES) {
                    return null;
                }
            }

            return [$mime, $bytes];
        } catch (ExceptionInterface|\InvalidArgumentException) {
            return null;
        } finally {
            if (isset($response)) {
                $response->cancel();
            }
        }
    }
}
