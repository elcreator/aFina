<?php

namespace Elcreator\aFina\Delivery;

/**
 * A condition that ends a park as done (DeliveryOutcome::park(release: ...)): an event of $eventTypes
 * of the subject, published after the delivery's own event, whose payload $field holds one of $values,
 * such as an order reaching a final status. Only the latest such event counts, so an order reopened
 * since does not release. The subject also wakes the park.
 */
final readonly class ParkRelease
{
    /**
     * @param list<string> $eventTypes
     * @param list<string> $values compared as strings
     */
    private function __construct(
        public Subject $subject,
        public array $eventTypes,
        public string $field,
        public array $values,
        public string $code,
    ) {
    }

    /**
     * @param Subject|array<string, mixed> $subject such as `['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '42']`
     * @param list<string> $eventTypes such as `['OrderUpdated']`
     * @param string $field a payload field, dots for nested ones, such as `status`
     * @param list<scalar> $values such as the shop's final status ids
     * @param string $code machine code kept with the delivery, such as `ORDER_CLOSED` (ErrorCode syntax)
     */
    public static function when(Subject|array $subject, array $eventTypes, string $field, array $values, string $code): self
    {
        $types = array_values(array_unique(array_filter($eventTypes, static fn ($t) => is_string($t) && preg_match('/^[A-Za-z][A-Za-z0-9_.]{0,127}$/D', $t) === 1)));
        $values = array_values(array_unique(array_map(static fn ($v) => is_bool($v) ? ($v ? '1' : '0') : (string) $v, array_filter($values, 'is_scalar'))));

        if ($types === [] || count($types) !== count($eventTypes) || $values === []
            || preg_match('/^[A-Za-z0-9_]+(\.[A-Za-z0-9_]+)*$/D', $field) !== 1
            || preg_match('/^[A-Z][A-Z0-9_]{2,63}$/D', $code) !== 1) {
            throw new \InvalidArgumentException('A park release is a subject, event types, a payload field, values and a code such as ORDER_CLOSED.');
        }

        return new self($subject instanceof Subject ? $subject : Subject::of($subject), $types, $field, $values, $code);
    }

    /** @return array{subject: array<string, string>, event_types: list<string>, field: string, values: list<string>, code: string} */
    public function toArray(): array
    {
        return ['subject' => $this->subject->toArray(), 'event_types' => $this->eventTypes, 'field' => $this->field, 'values' => $this->values, 'code' => $this->code];
    }

    /** The release of a stored `park_release`; null when it is empty or unreadable. */
    public static function fromStored(mixed $stored): ?self
    {
        $data = is_string($stored) ? json_decode($stored, true) : null;

        try {
            return is_array($data) ? self::when((array) ($data['subject'] ?? []), (array) ($data['event_types'] ?? []), (string) ($data['field'] ?? ''),
                (array) ($data['values'] ?? []), (string) ($data['code'] ?? '')) : null;
        } catch (\InvalidArgumentException|\TypeError) {
            return null;
        }
    }

    /** Whether a payload holds one of the values at the field. */
    public function matches(mixed $payload): bool
    {
        foreach (explode('.', $this->field) as $part) {
            if (!is_array($payload) || !array_key_exists($part, $payload)) {
                return false;
            }

            $payload = $payload[$part];
        }

        return is_scalar($payload) && in_array(is_bool($payload) ? ($payload ? '1' : '0') : (string) $payload, $this->values, true);
    }
}
