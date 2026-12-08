<?php

namespace Elcreator\aFina\Documents;

use Elcreator\aFina\Security\SecretMask;
use Illuminate\Container\Container;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\ConnectionInterface as DbConnection;

/**
 * Files of legal documents on aFina's disk (`documents.disk`, never a public one). put() hashes and
 * counts the content as it streams and refuses more than `documents.max_bytes`; the key is the SHA-256
 * of the content, so storing the same file twice keeps one copy and a stored file is never overwritten.
 * read() checks the hash and the size before it hands out a byte. Files leave aFina only through the
 * manager's permission-checked download; there is no public link.
 */
final class DocumentFiles
{
    public const DEFAULT_MAX_BYTES = 10485760;

    /** @var \Closure(string): Filesystem */
    private \Closure $disks;

    /** @param (\Closure(string): Filesystem)|null $disks a disk by name; the site's filesystem manager by default */
    public function __construct(
        private string $disk = 'storage',
        private string $path = 'afina/documents',
        private int $maxBytes = self::DEFAULT_MAX_BYTES,
        ?\Closure $disks = null,
    ) {
        $this->disks = $disks ?? static fn (string $name): Filesystem => Container::getInstance()->make('filesystem')->disk($name);
    }

    /** @param array<string, mixed> $settings the `documents` settings */
    public static function fromSettings(array $settings): self
    {
        return new self(
            is_string($settings['disk'] ?? null) && $settings['disk'] !== '' ? $settings['disk'] : 'storage',
            is_string($settings['path'] ?? null) ? $settings['path'] : 'afina/documents',
            max(1, (int) ($settings['max_bytes'] ?? self::DEFAULT_MAX_BYTES)),
        );
    }

    /**
     * Stores content on aFina's disk. Record the result with DocumentChange::$files or DocumentRegistry::attach().
     *
     * @param resource|string $content a readable stream, read to its end, or the bytes
     * @param string|null $name the file name a download offers, such as `FA-2027-0001.xml`
     * @param string|null $profile schema, customization or profile of a structured file
     * @param string|null $sourceUrl where the package's service keeps it too; credentials and secret parameters are masked
     * @throws DocumentFileException when the content is larger than `documents.max_bytes` or cannot be stored
     */
    public function put(mixed $content, string $role, string $mime, ?string $name = null, ?string $profile = null, ?string $sourceUrl = null): DocumentFile
    {
        $source = is_string($content) ? self::memory($content) : $content;

        if (!is_resource($source) || get_resource_type($source) !== 'stream') {
            throw new DocumentFileException('A document file is a readable stream or a string.');
        }

        $temp = self::memory('');

        try {
            [$sha256, $size] = $this->copy($source, $temp);
            $path = ltrim(trim($this->path, '/') . '/' . substr($sha256, 0, 2) . '/' . $sha256, '/');
            $disk = $this->disk($this->disk);
            rewind($temp);

            if (!$disk->exists($path) && $disk->writeStream($path, $temp) === false) {
                throw new DocumentFileException("The document file could not be written to the disk {$this->disk}.");
            }
        } finally {
            fclose($temp);

            if (is_string($content)) {
                fclose($source);
            }
        }

        return new DocumentFile($role, $mime, $sha256, $size, $this->disk, $path, self::name($name), $profile,
            $sourceUrl === null ? null : self::safeUrl($sourceUrl));
    }

    /**
     * The content of a stored file, checked against its hash and size, as a stream to read and close.
     *
     * @return resource
     * @throws DocumentFileException for an erased rendering, a file missing on its disk or content that no longer matches
     */
    public function read(DocumentFile $file): mixed
    {
        if (!$file->available()) {
            throw new DocumentFileException('The document file was erased.');
        }

        $disk = $this->disk($file->disk);
        $stream = $disk->exists($file->path) ? $disk->readStream($file->path) : null;

        if (!is_resource($stream)) {
            throw new DocumentFileException('The document file is missing on its disk.');
        }

        $copy = self::memory('');

        try {
            [$sha256, $size] = $this->copy($stream, $copy, PHP_INT_MAX);
        } catch (\Throwable $e) {
            fclose($copy);

            throw $e;
        } finally {
            fclose($stream);
        }

        if (!hash_equals($file->sha256, $sha256) || $size !== $file->size) {
            fclose($copy);

            throw new DocumentFileException('The document file does not match its recorded hash: it was changed or damaged on the disk.');
        }

        rewind($copy);

        return $copy;
    }

    /** Whether the bytes of a stored file are on its disk. */
    public function exists(DocumentFile $file): bool
    {
        return $this->disk($file->disk)->exists($file->path);
    }

    /**
     * Holds the documents file lock until the caller's transaction ends. Files are content-addressed and
     * shared, so adding a file row and deleting unreferenced bytes take this one lock: the deleter rechecks
     * the references and the adder checks the bytes are there, each under it. A row in afina_sequences
     * serves as the lock because every supported database can lock a row.
     */
    public static function lock(DbConnection $db): void
    {
        $db->table('afina_sequences')->insertOrIgnore(['name' => 'document_files', 'value' => 0]);
        $db->table('afina_sequences')->where('name', 'document_files')->lockForUpdate()->value('value');
    }

    /**
     * Deletes the bytes of an erased rendering unless a file row that is not erased still references them,
     * checked under lock().
     */
    public function deleteUnreferenced(DbConnection $db, DocumentFile $file): void
    {
        $db->transaction(function (DbConnection $db) use ($file) {
            self::lock($db);

            if (!$db->table('afina_document_files')->where('disk', $file->disk)->where('path', $file->path)->whereNull('erased_at')->exists()) {
                $this->delete($file);
            }
        });
    }

    /** Removes the content of a rendering an erasure removed; a missing file is no error. */
    public function delete(DocumentFile $file): void
    {
        $disk = $this->disk($file->disk);

        if ($disk->exists($file->path)) {
            $disk->delete($file->path);
        }
    }

    /** A URL without user info, fragment or secret query values; http or https only. */
    public static function safeUrl(string $url): string
    {
        $parts = parse_url(trim($url));

        if ($parts === false || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            throw new \InvalidArgumentException('A document file URL is an absolute http or https URL.');
        }

        $out = strtolower($parts['scheme']) . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');

        if (($parts['query'] ?? '') !== '') {
            parse_str($parts['query'], $query);
            $out .= '?' . http_build_query(SecretMask::tree($query), '', '&', PHP_QUERY_RFC3986);
        }

        if (strlen($out) > 2048) {
            throw new \InvalidArgumentException('A document file URL is at most 2048 bytes.');
        }

        return $out;
    }

    /**
     * @param resource $from
     * @param resource $to
     * @return array{0: string, 1: int} SHA-256 and size of what was copied
     */
    private function copy(mixed $from, mixed $to, ?int $limit = null): array
    {
        $limit ??= $this->maxBytes;
        $hash = hash_init('sha256');
        $size = 0;

        while (!feof($from)) {
            $chunk = fread($from, 65536);

            if ($chunk === false) {
                throw new DocumentFileException('The document file could not be read.');
            }

            $size += strlen($chunk);

            if ($size > $limit) {
                throw new DocumentFileException("The document file is larger than {$limit} bytes (documents.max_bytes).");
            }

            hash_update($hash, $chunk);
            fwrite($to, $chunk);
        }

        return [hash_final($hash), $size];
    }

    private function disk(string $name): Filesystem
    {
        $app = Container::getInstance();
        $config = $app->bound('config') ? $app['config']->get('filesystems.disks.' . $name) : null;

        // A disk with a URL or public visibility serves its files to anyone who guesses the path.
        if (is_array($config) && (($config['visibility'] ?? null) === 'public' || ($config['url'] ?? '') !== '')) {
            throw new DocumentFileException("The disk {$name} is public; documents.disk must name a private disk such as storage.");
        }

        return ($this->disks)($name);
    }

    /** @return resource */
    private static function memory(string $content): mixed
    {
        $stream = fopen('php://temp/maxmemory:2097152', 'w+b');
        fwrite($stream, $content);
        rewind($stream);

        return $stream;
    }

    private static function name(?string $name): ?string
    {
        $name = trim((string) preg_replace('/[\x00-\x1f\x7f\/\\\\"]+/', '', (string) $name));

        return $name === '' ? null : mb_substr($name, 0, 191);
    }
}
