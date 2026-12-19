<?php

namespace Elcreator\aFina\Documents\Issuers;

use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Connections\ConnectionRepository;
use Psr\Log\LoggerInterface;

/**
 * Switches the address rule on when the owner of a site that ran before it sets rules for who issues documents, or
 * connects a service that issues them: such orders need an address. What was there before the update (AddressRule::
 * before()) is not such a decision, so an update alone never changes a checkout. Runs with `afina:documents:issuers`.
 */
final class AddressDuty
{
    /** @param \Closure(): mixed $rules the live rules in use, by environment (IssuerRuleStore::setting()) */
    public function __construct(
        private AddressRule $rule,
        private DocumentIssuers $issuers,
        private ConnectionRepository $connections,
        private \Closure $rules,
        private LoggerInterface $logger,
    ) {
    }

    /** @return string|null what required it, when this call switched the rule on */
    public function check(): ?string
    {
        if ($this->rule->row() === null || $this->rule->enforced()) {
            return null;
        }

        $cause = $this->cause();

        if ($cause === null || !$this->rule->switchOn($cause)) {
            return null;
        }

        $this->logger->warning('aFina now requires an address with every order.', ['because' => $cause]);

        return $cause;
    }

    private function cause(): ?string
    {
        $before = $this->rule->before();
        $rules = ($this->rules)();

        if ($this->rule->awaitsIssuerRules() && is_array($rules) && ($rules['live'] ?? []) !== []) {
            return 'document_issuers.rules';
        }

        foreach (array_keys($this->issuers->issuing('live')) as $provider) {
            foreach ($this->connections->list($provider, 'active') as $connection) {
                if ($connection->environment() === 'live' && !in_array($connection->id(), $before['connections'], true)) {
                    return mb_strcut('issuer:' . $provider, 0, 64);
                }
            }
        }

        return null;
    }
}
