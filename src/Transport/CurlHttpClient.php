<?php

declare(strict_types=1);

namespace Logward\Transport;

use CurlHandle;
use Logward\Contracts\HttpClient;

/**
 * HTTP client on top of ext-curl, kept deliberately small.
 *
 * One curl handle is reused for every request, so in long running workers
 * the TLS connection to a destination stays open between batches instead
 * of being renegotiated each time.
 *
 * Fixed safety rules: certificates and host names are always verified,
 * TLS 1.2 is the minimum, and redirects are never followed, so a
 * misconfigured or hostile endpoint cannot bounce logs somewhere else.
 */
final class CurlHttpClient implements HttpClient
{
    private ?CurlHandle $handle = null;

    public function send(HttpRequest $request): HttpResponse
    {
        $url = $request->url;
        $method = $request->method;

        if ($url === '' || $method === '') {
            throw new TransportException('An HTTP request needs a URL and a method.');
        }

        $handle = $this->handle();
        $headers = [];

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $this->headerLines($request->headers),
            CURLOPT_TIMEOUT_MS => (int) ceil($request->timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) ceil($request->connectTimeout * 1000),
            // Needed for timeouts under one second to work on some systems.
            CURLOPT_NOSIGNAL => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$headers): int {
                $separator = strpos($line, ':');

                if ($separator !== false) {
                    $headers[strtolower(trim(substr($line, 0, $separator)))] = trim(substr($line, $separator + 1));
                }

                return strlen($line);
            },
        ];

        if ($method === 'GET') {
            $options[CURLOPT_HTTPGET] = true;
        } else {
            $options[CURLOPT_POSTFIELDS] = $request->body;
        }

        if ($request->bypassProxy) {
            $options[CURLOPT_PROXY] = '';
        }

        // Verification stays on; this only changes which authorities are trusted.
        $caFile = $request->caFile;

        if ($caFile !== null && $caFile !== '') {
            $options[CURLOPT_CAINFO] = $caFile;
        }

        curl_reset($handle);
        curl_setopt_array($handle, $options);

        $body = curl_exec($handle);

        if (! is_string($body)) {
            throw new TransportException(sprintf(
                'HTTP request to %s failed: %s',
                (string) parse_url($request->url, PHP_URL_HOST),
                curl_error($handle) ?: 'unknown cURL error',
            ));
        }

        /** @var array<string, string> $headers */
        return new HttpResponse(curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $headers, $body);
    }

    public function close(): void
    {
        // Dropping the last reference frees the handle and its connections.
        $this->handle = null;
    }

    private function handle(): CurlHandle
    {
        if ($this->handle === null) {
            $handle = curl_init();

            if ($handle === false) {
                throw new TransportException('Could not initialise cURL.');
            }

            $this->handle = $handle;
        }

        return $this->handle;
    }

    /**
     * @param  array<string, string>  $headers
     * @return list<string>
     */
    private function headerLines(array $headers): array
    {
        // An empty Expect stops cURL waiting for "100 Continue" on large bodies.
        $lines = ['Expect:'];

        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }

        return $lines;
    }
}
