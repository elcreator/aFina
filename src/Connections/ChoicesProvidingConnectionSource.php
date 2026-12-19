<?php

namespace Elcreator\aFina\Connections;

/**
 * A {@see ConnectionSource} that lists the allowed values of a field marked `choicesAfterConnect`, read from the
 * provider once the connection is authorized (the organizations of a Zoho account). Optional. aFina offers them in the
 * connection form and refuses a changed value that is not among them; config sync never asks.
 */
interface ChoicesProvidingConnectionSource extends ConnectionSource
{
    /**
     * Asked only for an authorized connection that is not disabled. May call the service, read-only. A failure may
     * throw: aFina shows its message (without secrets) and stores nothing blind.
     *
     * @param string $field a field of the provider's schema with `choicesAfterConnect`
     * @return list<array{value: string, label: string}>
     */
    public function fieldChoices(Connection $connection, string $field): array;
}
