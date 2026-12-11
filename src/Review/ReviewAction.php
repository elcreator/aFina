<?php

namespace Elcreator\aFina\Review;

use Elcreator\aFina\Security\SecretMask;

/**
 * One decision an operator can take on a review (such as `duplicate` or `both_real`), shown as its own button.
 * Only a source that implements {@see ResolvesWithAction} gets its actions shown and run.
 */
final readonly class ReviewAction
{
    public const MAX_KEY_BYTES = 64;

    public bool $needsConfirm;

    /**
     * @param string $key stable ASCII id passed back to resolveWith()
     * @param string $label a translation key of the package (`aExample::global.review_duplicate`) or plain text
     * @param string $confirm a warning shown next to the confirmation (a translation key or plain text), empty for none
     * @param bool $needsConfirm the source flags this action as one that always asks for a confirmation, also when the
     *                           site asks only for flagged ones (`reviews.confirm_all_actions` off); a warning flags it too
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $confirm = '',
        bool $needsConfirm = false,
    ) {
        $this->needsConfirm = $needsConfirm || trim($confirm) !== '';

        if (!self::validKey($key)) {
            throw new \InvalidArgumentException('A review action key is 1 to ' . self::MAX_KEY_BYTES . ' ASCII letters, digits, dots, dashes and underscores.');
        }

        if (trim($label) === '') {
            throw new \InvalidArgumentException('A review action needs a label.');
        }
    }

    public static function validKey(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9_.\-]{1,' . self::MAX_KEY_BYTES . '}$/D', $key) === 1;
    }

    /** @param self|array{key: string, label: string, confirm?: string|bool} $action `confirm: true` flags the action without a warning text */
    public static function from(self|array $action): self
    {
        if ($action instanceof self) {
            return $action;
        }

        $confirm = $action['confirm'] ?? '';

        return new self((string) ($action['key'] ?? ''), (string) ($action['label'] ?? ''), is_string($confirm) ? $confirm : '', $confirm === true);
    }

    /** @return array{key: string, label: string, confirm: string, needs_confirm: bool} */
    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => SecretMask::redact($this->label, 200), 'confirm' => SecretMask::redact($this->confirm, 500), 'needs_confirm' => $this->needsConfirm];
    }
}
