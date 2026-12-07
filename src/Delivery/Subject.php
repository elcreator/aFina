<?php

namespace Elcreator\aFina\Delivery;

use Elcreator\aFina\Events\EventValidator;

/**
 * An event subject a parked delivery waits on: the source, entity type and entity id of events,
 * such as `['source' => 'scommerce', 'entity_type' => 'order', 'entity_id' => '42']`. Its key is
 * the aggregate key of those events (`scommerce/order/42`).
 */
final readonly class Subject
{
    private function __construct(public string $source, public string $entityType, public string $entityId)
    {
    }

    /**
     * @param array{source?: mixed, entity_type?: mixed, entity_id?: mixed} $subject
     * @throws \InvalidArgumentException when a part is missing or is not valid in an event envelope
     */
    public static function of(array $subject): self
    {
        $source = $subject['source'] ?? null;
        $type = $subject['entity_type'] ?? null;
        $id = $subject['entity_id'] ?? null;
        $id = is_int($id) ? (string) $id : $id;

        if (!is_string($source) || preg_match('/^[a-z][a-z0-9._-]{1,63}$/D', $source) !== 1
            || !is_string($type) || preg_match('/^(x_)?[a-z][a-z0-9_]{1,63}$/D', $type) !== 1
            || !is_string($id) || $id === '' || strlen($id) > 191) {
            throw new \InvalidArgumentException('A subject is source, entity_type and entity_id as in an event envelope.');
        }

        return new self($source, $type, $id);
    }

    /**
     * One subject or a list of them, without duplicates.
     *
     * @param array<mixed> $subjects
     * @return list<self>
     */
    public static function list(array $subjects): array
    {
        if (isset($subjects['source']) || isset($subjects['entity_type']) || isset($subjects['entity_id'])) {
            $subjects = [$subjects];
        }

        $out = [];

        foreach ($subjects as $subject) {
            if (!is_array($subject)) {
                throw new \InvalidArgumentException('A subject is source, entity_type and entity_id as in an event envelope.');
            }

            $subject = self::of($subject);
            $out[$subject->key()] = $subject;
        }

        return array_values($out);
    }

    /** `source:entity_type:entity_id` as an operator types it, such as `scommerce:order:42`; the id may hold colons. */
    public static function parse(string $subject): self
    {
        $parts = explode(':', trim($subject), 3);

        return self::of(['source' => $parts[0], 'entity_type' => $parts[1] ?? null, 'entity_id' => $parts[2] ?? null]);
    }

    public function key(): string
    {
        return EventValidator::aggregateKey($this->source, $this->entityType, $this->entityId);
    }

    /** @return array{source: string, entity_type: string, entity_id: string} */
    public function toArray(): array
    {
        return ['source' => $this->source, 'entity_type' => $this->entityType, 'entity_id' => $this->entityId];
    }
}
