<?php

namespace Elcreator\aFina\Review;

use Elcreator\aFina\Security\SecretMask;

/**
 * One open review as a source reports it. Everything shown to the operator is cut and scrubbed of secret-looking
 * text by {@see toArray()}; a source still passes only what is safe to show: no customer data, no credentials.
 */
final readonly class ReviewItem
{
    /**
     * @param string $code a stable code such as POSSIBLE_DUPLICATE_REFUND
     * @param string $subject what it is about, as an id (`order:42`), not a person
     * @param string $title one line
     * @param string $remedy what to do, as finished text in the operator's language
     * @param array<string, scalar|null> $details safe facts (amounts, ids, dates)
     */
    public const MAX_ID_BYTES = 1024;

    public function __construct(
        public string $id,
        public string $code,
        public string $subject,
        public \DateTimeInterface $createdAt,
        public string $title,
        public string $remedy = '',
        public array $details = [],
    ) {
        // the id goes back to resolve()/dismiss() as shown, so it is never cut: a source keeps it within the limit
        if ($id === '' || strlen($id) > self::MAX_ID_BYTES) {
            throw new \InvalidArgumentException('A review id is 1 to ' . self::MAX_ID_BYTES . ' bytes.');
        }
    }

    /** @return array{id: string, code: string, subject: string, created_at: string, title: string, remedy: string, details: array<string, string>} */
    public function toArray(): array
    {
        $details = [];

        foreach (array_slice($this->details, 0, 20, true) as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $details[mb_substr((string) $key, 0, 64)] = SecretMask::redact(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, 300);
            }
        }

        return [
            'id' => $this->id,
            'code' => mb_substr($this->code, 0, 64),
            'subject' => SecretMask::redact($this->subject, 191),
            'created_at' => \DateTimeImmutable::createFromInterface($this->createdAt)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'title' => SecretMask::redact($this->title, 200),
            'remedy' => SecretMask::redact($this->remedy, 1000),
            'details' => $details,
        ];
    }
}
