<?php

namespace Elcreator\aFina\Documents\Issuers;

/** Whether new orders of an environment find a service that issues their documents. Reads local data only. */
final class IssuerReadiness
{
    /** Several services issue and no rule chooses between them. */
    public const UNSET = 'unset';
    /** The rules have a mistake, so none of them is used. */
    public const INVALID = 'invalid';

    public function __construct(private IssuerRegistry $registry, private IssuerRuleStore $store)
    {
    }

    /** Why new orders get no document unless a duty decides; null: nothing known is wrong. */
    public function problem(string $environment): ?string
    {
        $rules = $this->store->rules($environment);

        if ($rules->errors !== []) {
            // Without an issuing service nothing waits.
            return array_filter($this->services($environment), static fn (array $s) => $s['connected'] !== false) === [] ? null : self::INVALID;
        }

        return $rules->rules === [] && count(array_filter($this->services($environment), static fn (array $s) => $s['connected'] === true)) > 1 ? self::UNSET : null;
    }

    /** @return list<array{provider: string, label: string, connected: ?bool}> `connected` null: the package could not say */
    public function services(string $environment): array
    {
        $out = [];

        foreach ($this->registry->all() as $provider => $issuer) {
            try {
                $connected = $issuer->issuesIn($environment);
            } catch (\Throwable) {
                $connected = null;
            }

            $out[] = ['provider' => $provider, 'label' => trim($issuer->label()) === '' ? $provider : trim($issuer->label()), 'connected' => $connected];
        }

        return $out;
    }
}
