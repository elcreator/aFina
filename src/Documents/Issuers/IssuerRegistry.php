<?php

namespace Elcreator\aFina\Documents\Issuers;

use Elcreator\aFina\Documents\DocumentChange;

/** The services that issue order documents on this site, by provider id. Packages register in their service provider. */
final class IssuerRegistry
{
    /** @var array<string, DocumentIssuer> */
    private array $issuers = [];

    /** @throws \InvalidArgumentException for a bad provider id or one another class took */
    public function register(DocumentIssuer $issuer): void
    {
        $provider = $issuer->provider();

        if (preg_match(DocumentChange::PROVIDER, $provider) !== 1 || $provider === IssuerDecision::NOBODY) {
            throw new \InvalidArgumentException('A document issuer is registered under the provider id of its documents, such as fakturoid.');
        }

        if (isset($this->issuers[$provider]) && $this->issuers[$provider]::class !== $issuer::class) {
            throw new \InvalidArgumentException("The document issuer {$provider} is already registered by " . $this->issuers[$provider]::class . '.');
        }

        $this->issuers[$provider] = $issuer;
        ksort($this->issuers);
    }

    public function get(string $provider): ?DocumentIssuer
    {
        return $this->issuers[$provider] ?? null;
    }

    /** @return array<string, DocumentIssuer> by provider id, in its order */
    public function all(): array
    {
        return $this->issuers;
    }
}
