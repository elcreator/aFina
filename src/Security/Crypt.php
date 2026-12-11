<?php

namespace Elcreator\aFina\Security;

/**
 * Authenticated encryption for connection secrets (AES-256-GCM).
 *
 * Wire format: `afn1:` + base64(nonce[12] . tag[16] . ciphertext). The optional
 * context is authenticated but not stored, so a value copied to another row or
 * purpose fails to decrypt.
 *
 * Key source precedence: `AFINA_SECRET` environment variable, then the file
 * `core/custom/afina.secret`. A missing key fails closed. Keys are read once
 * per instance; changing the environment or file needs a process restart.
 * Key encoding: 32 random bytes as base64 (optional `base64:` prefix) or 64 hex characters.
 */
final class Crypt
{
    public const PREFIX = 'afn1:';
    public const MAX_PREVIOUS_KEYS = 3;

    private const NONCE_LENGTH = 12;
    private const TAG_LENGTH = 16;

    /** @var list<string> raw 32-byte keys */
    private array $previous;

    /**
     * @param list<string> $previousKeys encoded keys, newest first
     */
    public function __construct(private string $currentKey, array $previousKeys = [])
    {
        if (count($previousKeys) > self::MAX_PREVIOUS_KEYS) {
            throw new CryptException('Too many previous encryption keys.');
        }

        $this->currentKey = self::decodeKey($currentKey);
        $this->previous = array_map(self::decodeKey(...), array_values($previousKeys));
    }

    public static function fromEnvironment(?string $secretFile = null): self
    {
        $secretFile ??= (defined('EVO_CORE_PATH') ? EVO_CORE_PATH : '') . 'custom/afina.secret';

        $current = self::env('AFINA_SECRET');

        if ($current === '') {
            $current = is_file($secretFile) ? trim((string) file_get_contents($secretFile)) : '';
        }

        if ($current === '') {
            throw new CryptException('No encryption key is configured.');
        }

        $previous = array_values(array_filter(array_map('trim', explode(',', self::env('AFINA_SECRET_PREVIOUS')))));

        return new self($current, $previous);
    }

    /** A new encoded key suitable for AFINA_SECRET. */
    public static function generateKey(): string
    {
        return base64_encode(random_bytes(32));
    }

    /** Creates the secret file with a fresh key if absent; never overwrites. Returns whether it created it. */
    public static function provisionFile(string $path): bool
    {
        if (is_file($path) || !is_dir(dirname($path)) || !is_writable(dirname($path))) {
            return false;
        }

        // Created already private, so no other local user can read it before the chmod.
        $umask = umask(0077);

        try {
            $handle = @fopen($path, 'x');
        } finally {
            umask($umask);
        }

        if ($handle === false) {
            return false;
        }

        fwrite($handle, self::generateKey() . "\n");
        fclose($handle);
        @chmod($path, 0600);

        return true;
    }

    public function encrypt(string $plaintext, string $context = ''): string
    {
        $nonce = random_bytes(self::NONCE_LENGTH);
        $tag = '';
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $this->currentKey, OPENSSL_RAW_DATA, $nonce, $tag, $context, self::TAG_LENGTH);

        if ($cipher === false) {
            throw new CryptException('Encryption failed.');
        }

        return self::PREFIX . base64_encode($nonce . $tag . $cipher);
    }

    public function decrypt(string $payload, string $context = ''): string
    {
        return $this->open($payload, $context)[0];
    }

    /** True when the value is readable only with a previous key. Unreadable values throw. */
    public function needsRotation(string $payload, string $context = ''): bool
    {
        return $this->open($payload, $context)[1] > 0;
    }

    /** Re-encrypts under the current key. */
    public function rotate(string $payload, string $context = ''): string
    {
        return $this->encrypt($this->decrypt($payload, $context), $context);
    }

    /**
     * HMAC-SHA256 (hex) of $data under a subkey of the current key for $purpose: a stable
     * pseudonym, such as the subject reference in an audit line, that cannot be reversed by
     * hashing guessed small ids. It changes when the key is rotated.
     */
    public function keyedHash(string $data, string $purpose): string
    {
        if ($purpose === '') {
            throw new CryptException('A keyed hash needs a purpose.');
        }

        return hash_hmac('sha256', $data, hash_hmac('sha256', 'afina-keyed-hash:' . $purpose, $this->currentKey, true));
    }

    /** @return array{0: string, 1: int} plaintext and the index of the key that opened it (0 = current) */
    private function open(string $payload, string $context): array
    {
        $raw = str_starts_with($payload, self::PREFIX) ? base64_decode(substr($payload, strlen(self::PREFIX)), true) : false;

        if ($raw === false || strlen($raw) < self::NONCE_LENGTH + self::TAG_LENGTH) {
            throw new CryptException('Malformed ciphertext.');
        }

        $nonce = substr($raw, 0, self::NONCE_LENGTH);
        $tag = substr($raw, self::NONCE_LENGTH, self::TAG_LENGTH);
        $cipher = substr($raw, self::NONCE_LENGTH + self::TAG_LENGTH);

        foreach ([$this->currentKey, ...$this->previous] as $index => $key) {
            $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $context);

            if ($plain !== false) {
                return [$plain, $index];
            }
        }

        throw new CryptException('Ciphertext could not be authenticated.');
    }

    /** @internal raw 32 bytes of a base64 or hex encoded key */
    public static function decodeKey(string $encoded): string
    {
        $encoded = trim($encoded);

        if (preg_match('/^[0-9a-f]{64}$/i', $encoded)) {
            return (string) hex2bin($encoded);
        }

        $raw = base64_decode(str_starts_with($encoded, 'base64:') ? substr($encoded, 7) : $encoded, true);

        if ($raw === false || strlen($raw) !== 32) {
            throw new CryptException('The encryption key must be 32 random bytes encoded as base64 or hex.');
        }

        return $raw;
    }

    private static function env(string $name): string
    {
        $value = getenv($name);

        return trim(is_string($value) ? $value : (string) ($_ENV[$name] ?? ''));
    }
}
