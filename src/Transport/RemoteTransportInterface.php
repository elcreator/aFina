<?php

namespace Elcreator\aFina\Transport;

/**
 * Optional outbound transport to a hosted service. The kernel binds
 * {@see NullRemoteTransport} by default and runs fully without anything else;
 * an adapter package binds its own implementation in its ServiceProvider.
 *
 * Implementations own wire format, signatures and HTTP. The kernel only hands
 * over minimised records and stores what the receipts say.
 */
interface RemoteTransportInterface
{
    /** Local state only, no network call: the kernel asks it while wiring consumers. */
    public function capabilities(): TransportCapabilities;

    /**
     * Sends the batch and reports, per event, what the service durably received.
     * A retried batch carries the same event ids and bytes.
     */
    public function push(EventBatch $batch): TransportAcknowledgement;

    public function health(): TransportHealth;
}
