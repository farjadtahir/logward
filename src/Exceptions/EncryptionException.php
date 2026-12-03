<?php

declare(strict_types=1);

namespace Logward\Exceptions;

/**
 * Raised when a line cannot be encrypted or decrypted.
 *
 * When encryption fails while logging, the record is dropped rather than
 * written in plain text. When decryption fails, the line was tampered
 * with, is corrupt, or needs a key that is not configured.
 */
final class EncryptionException extends LogwardException
{
    public static function encryptFailed(string $reason): self
    {
        return new self('Logward could not encrypt a log line: '.$reason);
    }

    public static function decryptFailed(string $reason): self
    {
        return new self('Logward could not decrypt a log line: '.$reason);
    }

    public static function unknownKey(string $keyId): self
    {
        return new self(sprintf(
            'Logward has no key with id "%s". Add it to the previous keys so older lines can be read.',
            $keyId,
        ));
    }
}
