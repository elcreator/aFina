<?php

namespace Elcreator\aFina\Commerce;

final readonly class CustomerSnapshot
{
    /** @param string|null $localId null for a guest, who is identified by the stable token alone */
    public function __construct(
        public string $source,
        public ?string $localId,
        public ?string $guestIdentity,
        public string $name,
        public string $email,
        public string $phone,
    ) {
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'local_id' => $this->localId,
            'guest_identity' => $this->guestIdentity,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
        ];
    }
}
