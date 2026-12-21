<?php

namespace Elcreator\aFina\Settlement;

use Elcreator\aFina\Documents\DocumentChange;

/**
 * The registered {@see SettlementSource}s, by provider. A package registers when the registry is resolved:
 *
 *     $this->app->afterResolving(SettlementSources::class, static fn ($sources) => $sources->get('example') === null
 *         && $sources->add(new ExampleSettlementSource()));
 */
final class SettlementSources
{
    /** @var array<string, SettlementSource> */
    private array $sources = [];

    /** @throws \InvalidArgumentException for a bad or taken provider */
    public function add(SettlementSource $source): void
    {
        $provider = $source->provider();

        if (preg_match(DocumentChange::PROVIDER, $provider) !== 1 || isset($this->sources[$provider])) {
            throw new \InvalidArgumentException("The settlement source {$provider} is taken, or its provider is no lowercase id.");
        }

        $this->sources[$provider] = $source;
    }

    public function get(string $provider): ?SettlementSource
    {
        return $this->sources[$provider] ?? null;
    }

    /** @return array<string, SettlementSource> in registration order */
    public function all(): array
    {
        return $this->sources;
    }
}
