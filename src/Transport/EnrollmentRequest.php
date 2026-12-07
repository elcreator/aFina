<?php

namespace Elcreator\aFina\Transport;

/** Enrolment with an administrator-issued one-time token. */
final readonly class EnrollmentRequest
{
    /** @param list<string> $capabilities */
    public function __construct(
        public string $serviceUrl,
        #[\SensitiveParameter] public string $token,
        public string $instanceName,
        public string $residency = 'eu',
        public ?string $baseUrl = null,
        public array $capabilities = [],
    ) {
    }

    /** The token is a bearer secret: keep it out of dumps and logs. */
    public function __debugInfo(): array
    {
        return ['serviceUrl' => $this->serviceUrl, 'instanceName' => $this->instanceName, 'token' => '***'];
    }
}
