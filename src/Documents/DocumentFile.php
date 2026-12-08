<?php

namespace Elcreator\aFina\Documents;

/**
 * A file of a legal document, always stored by aFina (DocumentFiles::put()) with its SHA-256 and size,
 * which DocumentFiles::read() checks. Roles:
 *
 * - `original`: the structured document that is the legal invoice (UBL, FA, ISDOC), or the PDF where
 *   the PDF is the invoice. At most one per document, never replaced; give its schema or profile.
 * - `visual`: a rendering for people. The only role an erasure removes.
 * - `receipt`: the provider's acceptance or the UPO; `acknowledgement`: the tax authority's;
 *   `delivery_evidence`: proof of delivery or of a failed one; `other`.
 *
 * A URL of the package's service may supplement a stored file (`sourceUrl`); it never replaces it.
 */
final readonly class DocumentFile
{
    public const ORIGINAL = 'original';
    public const VISUAL = 'visual';
    public const RECEIPT = 'receipt';
    public const ACKNOWLEDGEMENT = 'acknowledgement';
    public const DELIVERY_EVIDENCE = 'delivery_evidence';
    public const OTHER = 'other';
    public const ROLES = [self::ORIGINAL, self::VISUAL, self::RECEIPT, self::ACKNOWLEDGEMENT, self::DELIVERY_EVIDENCE, self::OTHER];

    public const MIME = '/^[a-z]+\/[a-z0-9][a-z0-9.+_-]{0,99}$/D';

    /**
     * @param string|null $profile schema, customization or profile of a structured file, such as the Peppol BIS Billing 3.0 id
     * @param string|null $sourceUrl where the package's service keeps it too; stored without credentials or secret parameters
     * @param string|null $erasedAt set when an erasure removed the content of a visual rendering
     */
    public function __construct(
        public string $role,
        public string $mime,
        public string $sha256,
        public int $size,
        public string $disk,
        public string $path,
        public ?string $name = null,
        public ?string $profile = null,
        public ?string $sourceUrl = null,
        public ?string $id = null,
        public ?string $erasedAt = null,
    ) {
        if (!in_array($role, self::ROLES, true)) {
            throw new \InvalidArgumentException('A document file role is one of ' . implode(', ', self::ROLES) . '.');
        }

        if (preg_match(self::MIME, $mime) !== 1) {
            throw new \InvalidArgumentException('A document file needs a lowercase media type such as application/xml.');
        }

        if (preg_match('/^[0-9a-f]{64}$/D', $sha256) !== 1 || $size < 0) {
            throw new \InvalidArgumentException('A document file has a SHA-256 of 64 lowercase hex characters and a size.');
        }

        if ($profile !== null && ($profile === '' || mb_strlen($profile) > 191)) {
            throw new \InvalidArgumentException('A document file profile is 1 to 191 characters.');
        }
    }

    /** Whether aFina still holds the content: false once an erasure removed a visual rendering. */
    public function available(): bool
    {
        return $this->erasedAt === null;
    }

    /** The same file with a profile, a name or a URL of the package's service; the URL is masked (DocumentFiles::safeUrl()). */
    public function with(?string $profile = null, ?string $name = null, ?string $sourceUrl = null): self
    {
        return new self($this->role, $this->mime, $this->sha256, $this->size, $this->disk, $this->path, $name ?? $this->name,
            $profile ?? $this->profile, $sourceUrl === null ? $this->sourceUrl : DocumentFiles::safeUrl($sourceUrl), $this->id, $this->erasedAt);
    }

    /** Equal content in the same role. */
    public function sameAs(self $other): bool
    {
        return $this->role === $other->role && $this->sha256 === $other->sha256;
    }

    /**
     * Metadata only: never the disk, path or URL.
     *
     * @return array{id: ?string, role: string, mime: string, name: ?string, profile: ?string, sha256: string, size: int, available: bool}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role,
            'mime' => $this->mime,
            'name' => $this->name,
            'profile' => $this->profile,
            'sha256' => $this->sha256,
            'size' => $this->size,
            'available' => $this->available(),
        ];
    }
}
