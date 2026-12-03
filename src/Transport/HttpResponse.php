<?php

declare(strict_types=1);

namespace Logward\Transport;

/**
 * The parts of an HTTP response that destinations need.
 */
final class HttpResponse
{
    /**
     * @param  array<string, string>  $headers  Lowercase header names.
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers = [],
        public readonly string $body = '',
    ) {}

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * A short, single line excerpt of the body for error messages.
     */
    public function excerpt(int $length = 200): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', substr($this->body, 0, $length * 2)));

        return strlen($text) > $length ? substr($text, 0, $length).'...' : $text;
    }
}
