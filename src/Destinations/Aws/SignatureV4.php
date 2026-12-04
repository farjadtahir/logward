<?php

declare(strict_types=1);

namespace Logward\Destinations\Aws;

/**
 * Signs requests with AWS Signature Version 4.
 *
 * Every header given is signed, along with host and x-amz-date (and
 * x-amz-security-token for temporary credentials). The returned headers
 * replace the given ones; the body must be sent exactly as signed.
 */
final class SignatureV4
{
    private const ALGORITHM = 'AWS4-HMAC-SHA256';

    public function __construct(
        private readonly string $service,
        private readonly string $region,
    ) {}

    /**
     * @param  array<string, string>  $headers
     * @param  int|null  $now  Unix time to sign at; the current time by default.
     * @return array<string, string> The headers to send, with Authorization added.
     */
    public function sign(string $method, string $url, array $headers, string $body, AwsCredentials $credentials, ?int $now = null): array
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (isset($parts['port'])) {
            $host .= ':'.$parts['port'];
        }

        $timestamp = gmdate('Ymd\THis\Z', $now ?? time());
        $date = substr($timestamp, 0, 8);
        $scope = "{$date}/{$this->region}/{$this->service}/aws4_request";

        $headers['Host'] = $host;
        $headers['X-Amz-Date'] = $timestamp;

        if ($credentials->sessionToken !== null) {
            $headers['X-Amz-Security-Token'] = $credentials->sessionToken;
        }

        $canonicalHeaders = [];

        foreach ($headers as $name => $value) {
            $canonicalHeaders[strtolower($name)] = trim((string) preg_replace('/\s+/', ' ', $value));
        }

        ksort($canonicalHeaders, SORT_STRING);
        $signedHeaders = implode(';', array_keys($canonicalHeaders));
        $headerBlock = '';

        foreach ($canonicalHeaders as $name => $value) {
            $headerBlock .= "{$name}:{$value}\n";
        }

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            self::canonicalPath($parts['path'] ?? '/'),
            self::canonicalQuery($parts['query'] ?? ''),
            $headerBlock,
            $signedHeaders,
            hash('sha256', $body),
        ]);

        $stringToSign = implode("\n", [self::ALGORITHM, $timestamp, $scope, hash('sha256', $canonicalRequest)]);

        $key = hash_hmac('sha256', $date, 'AWS4'.$credentials->secretKey, true);
        $key = hash_hmac('sha256', $this->region, $key, true);
        $key = hash_hmac('sha256', $this->service, $key, true);
        $key = hash_hmac('sha256', 'aws4_request', $key, true);

        $headers['Authorization'] = sprintf(
            '%s Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            self::ALGORITHM,
            $credentials->accessKeyId,
            $scope,
            $signedHeaders,
            hash_hmac('sha256', $stringToSign, $key),
        );

        // cURL sets Host from the URL itself.
        unset($headers['Host']);

        return $headers;
    }

    private static function canonicalPath(string $path): string
    {
        if ($path === '') {
            return '/';
        }

        return implode('/', array_map(static fn (string $segment): string => rawurlencode(rawurldecode($segment)), explode('/', $path)));
    }

    private static function canonicalQuery(string $query): string
    {
        if ($query === '') {
            return '';
        }

        $pairs = [];

        foreach (explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $pairs[] = [rawurlencode(rawurldecode($name)), rawurlencode(rawurldecode($value))];
        }

        usort($pairs, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return implode('&', array_map(static fn (array $pair): string => $pair[0].'='.$pair[1], $pairs));
    }
}
