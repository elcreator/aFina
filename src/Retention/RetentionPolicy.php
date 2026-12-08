<?php

namespace Elcreator\aFina\Retention;

/**
 * The per-category retention table from config. Durations are proposals: nothing may be
 * deleted automatically unless auto_delete is on and an approval is recorded, and only
 * for categories that have a period.
 */
final class RetentionPolicy
{
    public const CATEGORIES = [
        'financial_evidence', 'legal_documents', 'replay_safety', 'raw_receipts', 'diagnostic_payloads',
        'personal_copies', 'operational_logs', 'security_state',
    ];

    /** @param array<string, int|null> $days */
    private function __construct(private array $days, private bool $autoDelete, private bool $approved)
    {
    }

    /** @param array<string, mixed> $config the `retention` config section */
    public static function fromConfig(array $config): self
    {
        $days = array_fill_keys(self::CATEGORIES, null);

        foreach ((array) ($config['categories'] ?? []) as $category => $row) {
            if (!in_array($category, self::CATEGORIES, true)) {
                throw new \InvalidArgumentException("Unknown retention category {$category}.");
            }

            $value = is_array($row) ? ($row['days'] ?? null) : $row;

            if ($value !== null && (!is_int($value) || $value < 1)) {
                throw new \InvalidArgumentException("Retention days of {$category} is a positive integer or null.");
            }

            $days[$category] = $value;
        }

        $approval = (array) ($config['approval'] ?? []);
        $approved = true;

        foreach (['approved_by', 'approved_at', 'policy_version'] as $field) {
            $approved = $approved && is_string($approval[$field] ?? null) && trim($approval[$field]) !== '';
        }

        return new self($days, (bool) ($config['auto_delete'] ?? false), $approved);
    }

    public function days(string $category): ?int
    {
        if (!array_key_exists($category, $this->days)) {
            throw new \InvalidArgumentException("Unknown retention category {$category}.");
        }

        return $this->days[$category];
    }

    /** @return array<string, int|null> */
    public function all(): array
    {
        return $this->days;
    }

    public function mayDelete(string $category): bool
    {
        return $this->autoDelete && $this->approved && $this->days($category) !== null;
    }
}
