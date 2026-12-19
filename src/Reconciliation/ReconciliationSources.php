<?php

namespace Elcreator\aFina\Reconciliation;

use Elcreator\aFina\Documents\DocumentChange;

/**
 * The registered {@see ReconciliationSource}s, by provider. A package registers in its service provider's boot():
 *
 *     $this->app->make(ReconciliationSources::class)->add(new MyReconciliationSource());
 */
final class ReconciliationSources
{
    /** @var array<string, ReconciliationSource> */
    private array $sources = [];

    /** @throws \InvalidArgumentException for a bad or taken provider */
    public function add(ReconciliationSource $source): void
    {
        $provider = $source->provider();

        if (preg_match(DocumentChange::PROVIDER, $provider) !== 1 || isset($this->sources[$provider])) {
            throw new \InvalidArgumentException("The reconciliation source {$provider} is taken, or its provider is no lowercase id.");
        }

        $this->sources[$provider] = $source;
    }

    public function get(string $provider): ?ReconciliationSource
    {
        return $this->sources[$provider] ?? null;
    }

    /** @return array<string, ReconciliationSource> in registration order */
    public function all(): array
    {
        return $this->sources;
    }
}
