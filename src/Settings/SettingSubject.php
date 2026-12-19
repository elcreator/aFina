<?php

namespace Elcreator\aFina\Settings;

/** The transaction that uses a setting, named like an event's entity: order 42 of sCommerce, an invoice, a payout. */
final readonly class SettingSubject
{
    /** @param string $purpose tells several uses by one transaction apart, such as `invoice` and `refund`; usually the consumer id */
    public function __construct(public string $source, public string $entityType, public string $entityId, public string $environment = '', public string $purpose = '')
    {
        foreach ([[$source, 64], [$entityType, 64], [$entityId, 191]] as [$value, $max]) {
            if ($value === '' || strlen($value) > $max) {
                throw new \InvalidArgumentException('A transaction is named by a source, a type and an id.');
            }
        }

        if (mb_strlen($environment) > 32 || strlen($purpose) > 64) {
            throw new \InvalidArgumentException('The environment is at most 32 characters and the purpose at most 64 bytes.');
        }
    }

    /** @return array<string, string> the columns that name it */
    public function toArray(): array
    {
        return ['source' => $this->source, 'entity_type' => $this->entityType, 'entity_id' => $this->entityId, 'environment' => $this->environment, 'purpose' => $this->purpose];
    }
}
