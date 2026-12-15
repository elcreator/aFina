<?php

namespace Elcreator\aFina\Connections\OAuth;

/**
 * A parameter of the provider's redirect back that picks the token endpoint of the grant, for providers with several
 * data centres such as Zoho (`accounts-server=https://accounts.zoho.eu`). Declared with {@see OAuthProfile::$tokenEndpoint}.
 *
 * The value must be `https://` and a host of the list, nothing else (an optional trailing slash): no userinfo, port,
 * path, query or suffix match. The endpoints are built from the listed host and the declared paths, never from the
 * value. The chosen token URL is stored with the grant ({@see OAuthCredentials::TOKEN_URL}) and used for the code
 * exchange, every refresh and the revocation (with `revokePath`) of that grant.
 */
final readonly class OAuthEndpointChoice
{
    /** The standard parameters of a redirect back, never a choice (Manager\OAuthCallback::PARAMS). */
    public const RESERVED = ['state', 'code', 'error', 'error_description', 'error_uri', 'iss'];

    /** @var list<string> */
    public array $hosts;

    /** @param list<string> $hosts */
    public function __construct(
        public string $param,
        array $hosts,
        public string $tokenPath,
        public ?string $revokePath = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $param) !== 1 || in_array($param, self::RESERVED, true)) {
            throw new \InvalidArgumentException('OAuthEndpointChoice: param is a short lowercase name other than the OAuth ones.');
        }

        $list = [];

        foreach ($hosts as $host) {
            if (!is_string($host) || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host) !== 1) {
                throw new \InvalidArgumentException('OAuthEndpointChoice: hosts are lowercase domain names.');
            }

            $list[] = $host;
        }

        if ($list === []) {
            throw new \InvalidArgumentException('OAuthEndpointChoice: at least one host.');
        }

        foreach ([$tokenPath, $revokePath ?? '/'] as $path) {
            if (preg_match('#^/[A-Za-z0-9._~/-]*$#D', $path) !== 1) {
                throw new \InvalidArgumentException('OAuthEndpointChoice: paths start with / and hold no query.');
            }
        }

        $this->hosts = array_values(array_unique($list));
    }

    /** The listed host the value names, or null for anything else. */
    public function host(string $value): ?string
    {
        if (preg_match('~^https://([A-Za-z0-9.-]{1,253})/?$~D', $value, $m) !== 1) {
            return null;
        }

        $host = strtolower($m[1]);

        return in_array($host, $this->hosts, true) ? $host : null;
    }

    public function tokenUrl(string $host): string
    {
        return 'https://' . $host . $this->tokenPath;
    }

    /** The host of a token URL this choice built (a stored one), or null when it is not one. */
    public function hostOfTokenUrl(string $url): ?string
    {
        foreach ($this->hosts as $host) {
            if ($url === $this->tokenUrl($host)) {
                return $host;
            }
        }

        return null;
    }

    public function revokeUrl(string $host): ?string
    {
        return $this->revokePath === null ? null : 'https://' . $host . $this->revokePath;
    }
}
