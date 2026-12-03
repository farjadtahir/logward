<?php

declare(strict_types=1);

namespace Logward\Security;

use Logward\Contracts\LineTransformer;
use Logward\Exceptions\EncryptionException;

/**
 * Encrypts each log line on its own with AES 256 GCM.
 *
 * Every line becomes a small JSON envelope, so encrypted files are still
 * JSON Lines that shippers can carry:
 *
 *     {"_enc":{"v":1,"kid":"k1","iv":"...","ct":"...","tag":"..."}}
 *
 * Per line encryption means a damaged or truncated file loses only the
 * damaged lines, and any single line can be decrypted alone. GCM also
 * authenticates each line, so an edited ciphertext fails to decrypt
 * instead of producing garbage. The key id is bound into the
 * authenticated data, so a line cannot be relabelled to another key.
 *
 * A fresh random 96 bit IV is used per line. That is safe for about four
 * billion lines per key; rotate keys long before that.
 */
final class LineEncrypter implements LineTransformer
{
    private const CIPHER = 'aes-256-gcm';

    private const IV_BYTES = 12;

    private const TAG_BYTES = 16;

    private const VERSION = 1;

    private const PREFIX = '{"_enc":';

    public function __construct(private readonly KeyRing $keys) {}

    public function transform(string $line): string
    {
        $plaintext = rtrim($line, "\n");
        $keyId = $this->keys->currentId();
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';

        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->keys->current(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            self::additionalData($keyId),
            self::TAG_BYTES,
        );

        if ($ciphertext === false) {
            throw EncryptionException::encryptFailed(openssl_error_string() ?: 'unknown OpenSSL error');
        }

        // Built by hand rather than with json_encode: every part is either a
        // validated key id or base64, neither of which needs escaping, and
        // this runs once per record.
        return self::PREFIX.'{"v":'.self::VERSION
            .',"kid":"'.$keyId
            .'","iv":"'.base64_encode($iv)
            .'","ct":"'.base64_encode($ciphertext)
            .'","tag":"'.base64_encode($tag)
            ."\"}}\n";
    }

    /**
     * Whether a line (with any hash chain removed) is an encrypted envelope.
     */
    public static function isEncrypted(string $line): bool
    {
        return str_starts_with($line, self::PREFIX);
    }

    /**
     * Restore the original line, without its trailing newline.
     *
     * @throws EncryptionException When the envelope is malformed, the key is unknown, or the line was altered.
     */
    public function decrypt(string $line): string
    {
        $envelope = json_decode(rtrim($line, "\n"), true);
        $data = is_array($envelope) ? ($envelope['_enc'] ?? null) : null;

        if (! is_array($data)
            || ($data['v'] ?? null) !== self::VERSION
            || ! is_string($data['kid'] ?? null)
            || ! is_string($data['iv'] ?? null)
            || ! is_string($data['ct'] ?? null)
            || ! is_string($data['tag'] ?? null)) {
            throw EncryptionException::decryptFailed('not a version 1 Logward envelope');
        }

        $key = $this->keys->get($data['kid']) ?? throw EncryptionException::unknownKey($data['kid']);
        $iv = base64_decode($data['iv'], true);
        $ciphertext = base64_decode($data['ct'], true);
        $tag = base64_decode($data['tag'], true);

        if ($iv === false || $ciphertext === false || $tag === false
            || strlen($iv) !== self::IV_BYTES || strlen($tag) !== self::TAG_BYTES) {
            throw EncryptionException::decryptFailed('envelope fields are not valid base64 of the expected size');
        }

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, self::additionalData($data['kid']));

        if ($plaintext === false) {
            throw EncryptionException::decryptFailed('authentication failed; the line was altered or the key is wrong');
        }

        return $plaintext;
    }

    private static function additionalData(string $keyId): string
    {
        return 'logward.v'.self::VERSION.'.'.$keyId;
    }
}
