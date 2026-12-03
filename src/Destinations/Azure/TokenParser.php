<?php

declare(strict_types=1);

namespace Logward\Destinations\Azure;

use Logward\Exceptions\DestinationException;
use Logward\Transport\HttpResponse;

/**
 * Reads the token responses of Entra ID and of managed identity endpoints.
 *
 * Entra returns expires_in as a number; managed identity endpoints return
 * expires_in and expires_on as strings. Both are handled.
 */
final class TokenParser
{
    public static function parse(HttpResponse $response, string $destination, int $now): AccessToken
    {
        $data = json_decode($response->body, true);
        $token = is_array($data) ? ($data['access_token'] ?? null) : null;

        if (! is_array($data) || ! is_string($token) || $token === '') {
            throw DestinationException::deliveryFailed($destination, 'the Azure token response had no access_token');
        }

        $expiresOn = $data['expires_on'] ?? null;
        $expiresIn = $data['expires_in'] ?? null;

        $expiresAt = match (true) {
            is_numeric($expiresOn) => (int) $expiresOn,
            is_numeric($expiresIn) => $now + (int) $expiresIn,
            // Entra tokens last at least an hour; assume a safe minimum if the field is missing.
            default => $now + 600,
        };

        return new AccessToken($token, $expiresAt);
    }
}
