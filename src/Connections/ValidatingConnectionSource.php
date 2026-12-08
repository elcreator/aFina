<?php

namespace Elcreator\aFina\Connections;

/**
 * A {@see ConnectionSource} that checks the settings of its providers before they are stored, in
 * the manager, the console, the agent tools and `afina:connections:sync` alike. Optional: a source
 * that only implements ConnectionSource is not asked. {@see AbstractConnectionSource} has an empty
 * default.
 */
interface ValidatingConnectionSource extends ConnectionSource
{
    /**
     * Checks the public settings about to be stored, already typed by the schema and merged with
     * the settings kept (undeclared and bound after connect ones). Local only: never call the
     * service here, `check()` does that after the save. Secrets are not passed.
     *
     * @param array<string, mixed> $fields the settings by field key
     * @param ConnectionSchema $schema the provider's schema, for a source of several providers
     * @param string $environment the connection's environment
     * @param ?Connection $current the stored connection; null when it is being created
     * @return array<string, string> a message by field key, without secrets; empty when the settings are fine
     */
    public function validate(array $fields, ConnectionSchema $schema, string $environment, ?Connection $current = null): array;
}
