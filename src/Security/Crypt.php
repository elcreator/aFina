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

    public const SOURCE_ENV = 'env';
    public const SOURCE_FILE = 'file';
    public const SOURCE_MISSING = 'missing';
    public const SOURCE_UNREADABLE = 'unreadable';
    public const SOURCE_INVALID = 'invalid';

    public static function fromEnvironment(?string $secretFile = null): self
    {
        $current = self::currentEncoded($secretFile);

        if ($current === '') {
            throw new MissingSecretException('No encryption key is configured.');
        }

        $previous = array_values(array_filter(array_map('trim', explode(',', self::env('AFINA_SECRET_PREVIOUS')))));

        return new self($current, $previous);
    }

    public static function defaultFile(): string
    {
        return (defined('EVO_CORE_PATH') ? EVO_CORE_PATH : '') . 'custom/afina.secret';
    }

    /** Whether a key is set at all, usable or not: in the environment, as a non-empty key file or an unreadable one. */
    public static function isConfigured(?string $secretFile = null): bool
    {
        try {
            return self::currentEncoded($secretFile) !== '';
        } catch (UnreadableSecretException) {
            return true;
        }
    }

    /**
     * Where the key comes from (SOURCE_ENV, SOURCE_FILE), or SOURCE_MISSING, SOURCE_UNREADABLE for a key file this
     * process cannot read, SOURCE_INVALID for a malformed key (also in AFINA_SECRET_PREVIOUS). Never the key itself.
     */
    public static function source(?string $secretFile = null): string
    {
        try {
            self::fromEnvironment($secretFile);
        } catch (MissingSecretException) {
            return self::SOURCE_MISSING;
        } catch (UnreadableSecretException) {
            return self::SOURCE_UNREADABLE;
        } catch (CryptException) {
            return self::SOURCE_INVALID;
        }

        return self::env('AFINA_SECRET') !== '' ? self::SOURCE_ENV : self::SOURCE_FILE;
    }

    /** Creates the key file once when no key is configured; never overwrites. Returns whether it created it. */
    public static function provision(?string $secretFile = null): bool
    {
        return self::env('AFINA_SECRET') === '' && self::provisionFile($secretFile ?? self::defaultFile());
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
        return self::hashWith($this->currentKey, $data, $purpose);
    }

    /** A keyedHash() to keep and compare later with checkMark(): `<id of the key>:<hash>`. */
    public function mark(#[\SensitiveParameter] string $data, string $purpose): string
    {
        return self::keyId($this->currentKey) . ':' . $this->keyedHash($data, $purpose);
    }

    /** Whether a mark() was made of this data, under the current or a previous key; null when its key is not configured any more. */
    public function checkMark(string $mark, #[\SensitiveParameter] string $data, string $purpose): ?bool
    {
        [$id, $hash] = explode(':', $mark, 2) + [1 => ''];

        foreach ([$this->currentKey, ...$this->previous] as $key) {
            if (hash_equals(self::keyId($key), $id)) {
                return hash_equals(self::hashWith($key, $data, $purpose), $hash);
            }
        }

        return null;
    }

    private static function keyId(string $key): string
    {
        return substr(self::hashWith($key, '', 'key-id'), 0, 8);
    }

    private static function hashWith(string $key, string $data, string $purpose): string
    {
        if ($purpose === '') {
            throw new CryptException('A keyed hash needs a purpose.');
        }

        return hash_hmac('sha256', $data, hash_hmac('sha256', 'afina-keyed-hash:' . $purpose, $key, true));
    }

    /**
     * keyedHash() under the current key and every previous one, by a short id of the key and the current one first:
     * two stored results are comparable when they share a key id, also across a rotation.
     *
     * @return non-empty-array<string, string>
     */
    public function keyedHashes(string $data, string $purpose): array
    {
        $hashes = [];

        foreach ([$this->currentKey, ...$this->previous] as $key) {
            $crypt = new self(bin2hex($key));
            $hashes['k' . substr($crypt->keyedHash('key-id', $purpose), 0, 8)] = $crypt->keyedHash($data, $purpose);
        }

        return $hashes;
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

    private static function currentEncoded(?string $secretFile): string
    {
        $current = self::env('AFINA_SECRET');

        if ($current === '') {
            $secretFile ??= self::defaultFile();

            if (!is_file($secretFile)) {
                return '';
            }

            $read = is_readable($secretFile) ? @file_get_contents($secretFile) : false;

            // Typically created by a migrate run as another user than the one the scheduler runs as.
            if ($read === false) {
                throw new UnreadableSecretException('The key file core/custom/afina.secret cannot be read.');
            }

            $current = trim($read);
        }

        return $current;
    }

    private static function env(string $name): string
    {
        $value = getenv($name);

        return trim(is_string($value) ? $value : (string) ($_ENV[$name] ?? ''));
    }
}
