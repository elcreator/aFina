<?php

namespace Elcreator\aFina\Transport;

/**
 * Optional management channel of a hosted transport: enrolment, the agent
 * hello and disconnection. Not bound by default; check `bound()` before use.
 */
interface RemoteManagementTransportInterface
{
    public function enroll(EnrollmentRequest $request): EnrollmentResult;

    public function hello(AgentHello $hello): AgentConfiguration;

    /**
     * Pending remote deliveries and checkpoints stay as they are; the result lists
     * the connections whose hand-back to direct mode the service acknowledged.
     */
    public function disconnect(DisconnectRequest $request): DisconnectResult;
}
