<?php

namespace Elcreator\aFina\Transport;

final readonly class EnrollmentResult
{
    /** @param list<string> $grantedScopes */
    public function __construct(
        public string $instanceId,
        public string $tenantId,
        public string $kid,
        public string $status,
        public array $grantedScopes,
        public string $negotiatedProtocol,
    ) {
    }

    public function pendingApproval(): bool
    {
        return $this->status === 'pending_approval';
    }
}
