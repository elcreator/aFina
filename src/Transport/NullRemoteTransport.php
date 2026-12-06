<?php

namespace Elcreator\aFina\Transport;

/** The default: no hosted service. Nothing is sent and nothing is ever acknowledged. */
final class NullRemoteTransport implements RemoteTransportInterface
{
    public function capabilities(): TransportCapabilities
    {
        return TransportCapabilities::disabled();
    }

    public function push(EventBatch $batch): TransportAcknowledgement
    {
        return TransportAcknowledgement::inactive();
    }

    public function health(): TransportHealth
    {
        return TransportHealth::disabled();
    }
}
