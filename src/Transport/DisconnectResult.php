<?php

namespace Elcreator\aFina\Transport;

use Elcreator\aFina\Connections\HandoverAcknowledgement;

final readonly class DisconnectResult
{
    /**
     * @param list<HandoverAcknowledgement> $handovers one per connection the service released;
     *        apply each with ConnectionRepository::switchSyncMode()
     */
    public function __construct(public string $status, public array $handovers = [])
    {
        foreach ($handovers as $handover) {
            if (!$handover instanceof HandoverAcknowledgement) {
                throw new \InvalidArgumentException('Handovers are HandoverAcknowledgement values.');
            }
        }
    }
}
