<?php

namespace Elcreator\aFina\Connections\OAuth;

/**
 * What a token endpoint answered: the access token, the refresh token when it sent one, the lifetime in seconds when
 * it said one, the granted scope and the claims and fields the profile asked for (strings, unverified hints).
 */
final readonly class OAuthGrant
{
    /** @param array<string, string> $claims */
    public function __construct(
        public string $accessToken,
        public ?string $refreshToken = null,
        public ?int $expiresIn = null,
        public string $scope = '',
        public array $claims = [],
    ) {
    }
}
