<?php

namespace Elcreator\aFina\Setup;

use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Capabilities\CapabilityRegistry;
use Elcreator\aFina\Connections\ConnectionChecks;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\IssuerRuleStore;
use Elcreator\aFina\Delivery\ConsumerPauses;
use Elcreator\aFina\Support\BusinessZone;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * A fingerprint of the settings the checks look at: connections with their last check, mappings, the rules for who
 * issues, the address rule, the time zone of the business, paused consumers and what packages declare. A result of another fingerprint is out of date. What a package
 * keeps in settings of its own is not part of it; the regular run picks that up.
 */
class SetupState
{
    public function __construct(private Container $app)
    {
    }

    /** Null when it cannot be read: nothing can be told to be up to date then. */
    public function current(): ?string
    {
        try {
            $checks = $this->app->make(SetupChecks::class);
            $db = DB::connection();
            $connections = $db->table('afina_connections')->orderBy('id')->get(['id', 'status', 'config_revision', 'credentials_revision', 'health'])
                ->map(static fn (object $c) => [(string) $c->id, (string) $c->status, (int) $c->config_revision, (int) $c->credentials_revision,
                    json_decode((string) $c->health, true)['checked_at'] ?? null])->all();
            $mappings = $db->table('afina_mappings')->selectRaw('count(*) as n, sum(revision) as revisions, max(updated_at) as changed')->first();
            $environments = array_values(array_unique(['live', 'test', ...$db->table('afina_connections')->distinct()->orderBy('environment')->pluck('environment')->map('strval')->all()]));
            $rules = array_map(fn (string $e) => $this->app->make(IssuerRuleStore::class)->rules($e)->entries, $environments);

            return hash('sha256', json_encode([
                $connections,
                $this->app->make(ConnectionChecks::class)->state(),
                // The time too: one mapping deleted and another added leave both numbers as they were.
                [(int) $mappings->n, (int) $mappings->revisions, (string) $mappings->changed],
                $rules,
                array_keys($this->app->make(IssuerRegistry::class)->all()),
                $this->app->make(AddressRule::class)->enforced(),
                (array) BusinessZone::current(),
                // The delivery worker pauses and resumes by itself.
                array_map(static fn (array $p) => [$p['consumer_id'], $p['reason']], array_values(array_filter($this->app->make(ConsumerPauses::class)->all(), static fn (array $p) => $p['paused']))),
                array_map(static fn ($d) => [$d->provider, $d->revision], $this->app->make(CapabilityRegistry::class)->all()),
                array_keys($checks->all()),
                $checks->describedProviders(),
            ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (\Throwable) {
            return null;
        }
    }
}
