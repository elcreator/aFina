<?php

namespace Elcreator\aFina\Finance\External;

use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\References\ExternalIdentity;

/**
 * An order an external movement may belong to. Only a target with a binding that aFina's references confirm (the
 * invoice the movement was applied to points at this order) can be adopted without a person; others are suggestions.
 */
final readonly class AdoptionTarget
{
    /**
     * @param string $organization the organization the invoice lives in, '' when the service has none
     * @param int|null $dueMinor what the order owes in total in $currency, before promotional vouchers used on it (aFina takes them off); null when unknown
     * @param ExternalIdentity|null $binding the service's invoice the movement was applied to
     * @param string $label how a person recognises it, such as the invoice number; no personal data
     */
    public function __construct(
        public OrderIdentity $order,
        public string $organization,
        public string $currency,
        public ?int $dueMinor,
        public ?ExternalIdentity $binding = null,
        public string $label = '',
    ) {
        if (strlen($organization) > 191 || strlen($currency) !== 3 || ($dueMinor !== null && $dueMinor < 0) || strlen($label) > 191
            || !EventValidator::boundedString($order->localId, 1, 64) || !EventValidator::boundedString($order->source, 1, 64)) {
            throw new FinanceException('An adoption target names its order, organization, currency and a due amount of zero or more.');
        }
    }

    /** The order as the manager chooses it: source, type and id; the environment is the movement's. */
    public function key(): string
    {
        return $this->order->source . ':' . $this->order->localType . ':' . $this->order->localId;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key(),
            'environment' => $this->order->environment,
            'source' => $this->order->source,
            'type' => $this->order->localType,
            'id' => $this->order->localId,
            'organization' => $this->organization,
            'currency' => $this->currency,
            'due_minor' => $this->dueMinor,
            'bound' => $this->binding !== null,
            'label' => $this->label,
            'binding' => $this->binding === null ? null : [
                'provider' => $this->binding->provider,
                'entity_type' => $this->binding->entityType,
                'external_id' => $this->binding->externalId,
                'connection_id' => $this->binding->connectionId,
                'environment' => $this->binding->environment,
                'role' => $this->binding->role,
            ],
        ];
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        $binding = $row['binding'] ?? null;

        return new self(new OrderIdentity((string) $row['environment'], (string) $row['source'], (string) $row['id'], (string) $row['type']),
            (string) $row['organization'], (string) $row['currency'], isset($row['due_minor']) ? (int) $row['due_minor'] : null,
            is_array($binding) ? new ExternalIdentity((string) $binding['provider'], (string) $binding['entity_type'], (string) $binding['external_id'],
                (string) $binding['connection_id'], (string) $binding['environment'], isset($binding['role']) ? (string) $binding['role'] : null) : null,
            (string) ($row['label'] ?? ''));
    }
}
