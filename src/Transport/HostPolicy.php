<?php

declare(strict_types=1);

namespace Logward\Transport;

use Logward\Exceptions\ConfigurationException;

/**
 * Rules every destination URL must pass before a channel will start.
 *
 *  - HTTPS only. Plain HTTP is accepted for localhost so you can test
 *    against a local collector, and for any host when a destination opts
 *    in with allow_http (meant for services on a private network).
 *  - No user name or password inside the URL, where they would end up in
 *    error messages.
 *  - When an allow list is set (logward.allowed_hosts), the host must be on
 *    it. "*.example.com" matches any subdomain of example.com.
 *
 * Checked once at channel creation, so a typo or a tampered env variable
 * cannot send logs to an unexpected server.
 */
final class HostPolicy
{
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '[::1]', '::1'];

    /**
     * @param  list<string>  $allowedHosts  Lowercase host names or "*.suffix" patterns. Empty allows any host.
     */
    public function __construct(private readonly array $allowedHosts = []) {}

    /**
     * @param  list<string>  $allowedHosts
     */
    public static function allowing(array $allowedHosts): self
    {
        return new self(array_map('strtolower', $allowedHosts));
    }

    /**
     * @param  string  $path  Config path, for error messages.
     * @param  bool  $allowHttp  Accept plain HTTP for any host, not only localhost.
     *
     * @throws ConfigurationException
     */
    public function assertAllowed(string $url, string $path, bool $allowHttp = false): void
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw ConfigurationException::invalidValue($path, 'a full https:// URL', $url);
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new ConfigurationException(sprintf('Logward %s must not contain a user name or password.', $path));
        }

        if ($scheme !== 'https' && ! ($scheme === 'http' && ($allowHttp || in_array($host, self::LOCAL_HOSTS, true)))) {
            throw new ConfigurationException(sprintf(
                'Logward %s must use https:// (plain http is only allowed for localhost, or with allow_http on), got "%s".',
                $path,
                $scheme,
            ));
        }

        if ($this->allowedHosts !== [] && ! $this->isAllowed($host)) {
            throw new ConfigurationException(sprintf(
                'Logward %s points to "%s", which is not in logward.allowed_hosts.',
                $path,
                $host,
            ));
        }
    }

    private function isAllowed(string $host): bool
    {
        foreach ($this->allowedHosts as $allowed) {
            if ($allowed === $host) {
                return true;
            }

            if (str_starts_with($allowed, '*.') && str_ends_with($host, substr($allowed, 1))) {
                return true;
            }
        }

        return false;
    }
}
