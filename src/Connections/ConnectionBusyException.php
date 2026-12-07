<?php

namespace Elcreator\aFina\Connections;

/** A poller took a checkpoint lease of the connection while it was being deleted. */
final class ConnectionBusyException extends ConnectionException
{
}
