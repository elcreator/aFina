<?php

namespace Elcreator\aFina\Settlement;

use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Events\EventValidator;

/** Whose balance it is: one account at one provider. Scopes never mix and never fall back to each other. */
final readonly class SettlementScope
{
    /**
     * @param string $provider such as `stripe`
     * @param string $environment `live` or `test`
     * @param string $account the account as the provider names it, such as its merchant id; '' when a connection has one only
     */
    public function __construct(public string $provider, public string $environment, public string $connectionId = '', public string $account = '')
    {
        if (preg_match(DocumentChange::PROVIDER, $provider) !== 1 || !in_array($environment, ['live', 'test'], true)
            || !EventValidator::boundedString($connectionId, 0, 36) || !EventValidator::boundedString($account, 0, 64)) {
            throw new \InvalidArgumentException('A settlement scope has a lowercase provider, the environment live or test, and a connection id of at most 36 and an account of at most 64 characters.');
        }
    }

    /** @return array{provider: string, connection_id: string, environment: string, account: string} */
    public function toArray(): array
    {
        return ['provider' => $this->provider, 'connection_id' => $this->connectionId, 'environment' => $this->environment, 'account' => $this->account];
    }

    /** @internal from a database row */
    public static function ofRow(object $row): self
    {
        return new self((string) $row->provider, (string) $row->environment, (string) $row->connection_id, (string) $row->account);
    }
}
