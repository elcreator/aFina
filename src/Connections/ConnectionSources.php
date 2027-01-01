<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFina\Webhooks\WebhookEndpoint;

/** The registered {@see ConnectionSource}s; the first that declares a provider answers for it. */
final class ConnectionSources
{
    /** Most choices shown for one field. */
    public const MAX_CHOICES = 500;

    /** Most choices accepted from a provider for one field; a longer answer is refused, not cut. */
    public const HARD_MAX_CHOICES = 10000;

    /** Most links shown for one connection or document. */
    public const MAX_LINKS = 10;

    /** @var list<ConnectionSource> */
    private array $sources = [];

    public function add(ConnectionSource $source): void
    {
        $this->sources[] = $source;
    }

    /** @return list<ConnectionSchema> one per provider, sorted by provider id */
    public function schemas(): array
    {
        $out = [];

        foreach ($this->sources as $source) {
            foreach ($source->schemas() as $schema) {
                $out[$schema->provider] ??= $schema;
            }
        }

        ksort($out, SORT_STRING);

        return array_values($out);
    }

    public function schema(string $provider): ?ConnectionSchema
    {
        return $this->find($provider)[1];
    }

    public function check(Connection $connection, ?string $actorId): ?ConnectionCheck
    {
        $source = $this->find($connection->provider())[0];

        return $source?->check($connection, $actorId);
    }

    /**
     * The answering source's objections to the settings (ValidatingConnectionSource); none from a
     * source that does not validate. Messages are cut and scrubbed of secret-looking text.
     *
     * @param array<string, mixed> $fields
     * @return array<string, string> a message by field key
     */
    public function validate(ConnectionSchema $schema, array $fields, string $environment, ?Connection $current = null): array
    {
        $source = $this->find($schema->provider)[0];

        if (!$source instanceof ValidatingConnectionSource) {
            return [];
        }

        $out = [];

        foreach ($source->validate($fields, $schema, $environment, $current) as $field => $message) {
            $out[(string) $field] = SecretMask::redact(is_string($message) ? $message : 'is not valid', 300);
        }

        return $out;
    }

    /**
     * The values the answering source offers for a field chosen after connect (ChoicesProvidingConnectionSource),
     * cleaned: a string value and label each, no duplicates, at most HARD_MAX_CHOICES.
     *
     * @return list<array{value: string, label: string}>
     * @throws ConnectionException when the source does not list choices or lists more than HARD_MAX_CHOICES; whatever the source throws passes through
     */
    public function choices(Connection $connection, string $field): array
    {
        $source = $this->find($connection->provider())[0];

        if (!$source instanceof ChoicesProvidingConnectionSource) {
            throw new ConnectionException("{$connection->provider()} lists no choices for {$field}.");
        }

        $out = [];

        foreach ($source->fieldChoices($connection, $field) as $choice) {
            $value = is_array($choice) && is_scalar($choice['value'] ?? null) ? (string) $choice['value'] : '';

            if ($value === '' || strlen($value) > ConnectionField::MAX_LENGTH || isset($out[$value])) {
                continue;
            }

            $label = is_scalar($choice['label'] ?? null) ? trim((string) $choice['label']) : '';
            $out[$value] = ['value' => $value, 'label' => SecretMask::redact($label === '' ? $value : $label, 200)];

            if (count($out) > self::HARD_MAX_CHOICES) {
                throw new ConnectionException("{$connection->provider()} lists more than " . self::HARD_MAX_CHOICES . " choices for {$field}.");
            }
        }

        return array_values($out);
    }

    /**
     * The answering source's links into the service's web app for the connection, or for a document of it
     * (LinkingConnectionSource). A source that fails has none: a link never breaks the page it is on.
     *
     * @return list<array{label: string, url: string}>
     */
    public function links(Connection $connection, ?LegalDocument $document = null): array
    {
        $source = $this->find($connection->provider())[0];

        if (!$source instanceof LinkingConnectionSource) {
            return [];
        }

        try {
            $links = $document === null ? $source->connectionLinks($connection) : $source->documentLinks($connection, $document);
        } catch (\Throwable) {
            return [];
        }

        $out = [];

        foreach ($links as $link) {
            $label = is_array($link) && is_string($link['label'] ?? null) ? trim($link['label']) : '';
            $url = is_array($link) && is_string($link['url'] ?? null) ? $link['url'] : '';

            if ($label !== '' && self::webAddress($url) && count($out) < self::MAX_LINKS) {
                $out[] = ['label' => mb_substr($label, 0, 200), 'url' => $url];
            }
        }

        return $out;
    }

    /** Where the answering source receives the connection's webhooks (WebhookConnectionSource); null without one or when it fails. */
    public function webhookEndpoint(Connection $connection): ?WebhookEndpoint
    {
        $source = $this->find($connection->provider())[0];

        try {
            return $source instanceof WebhookConnectionSource ? $source->webhookEndpoint($connection) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** An https address without credentials in it; nothing a browser would run or a reader would mistake. */
    private static function webAddress(string $url): bool
    {
        $parts = strlen($url) <= 2048 && preg_match('/^[\x21-\x7e]+$/D', $url) === 1 ? parse_url($url) : false;

        return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') !== '' && !isset($parts['user']) && !isset($parts['pass']);
    }

    /** Whether connections of the provider may be connected with OAuth, so its app needs aFina's redirect URI. */
    public function offersOAuth(string $provider): bool
    {
        return $this->find($provider)[0] instanceof OAuth\OAuthConnectionSource;
    }

    /**
     * The OAuth profile of the connection from the answering source (OAuth\OAuthConnectionSource), or null.
     *
     * @throws ConnectionException when the provider's schema declares a key aFina keeps for OAuth
     */
    public function oauthProfile(Connection $connection): ?OAuth\OAuthProfile
    {
        [$source, $schema] = $this->find($connection->provider());
        $profile = $source instanceof OAuth\OAuthConnectionSource ? $source->oauthProfile($connection) : null;

        if ($profile !== null && array_intersect(array_map(static fn (ConnectionField $f) => $f->key, $schema->fields), OAuth\OAuthCredentials::KEYS) !== []) {
            throw new ConnectionException("Connection schema {$schema->provider}: a field uses a key aFina keeps for OAuth tokens.");
        }

        return $profile;
    }

    /**
     * Null when the answering source accepts a new grant or does not judge grants (OAuth\TokenEndpointVetoingConnectionSource,
     * else OAuth\GrantVetoingConnectionSource), else its reason. $tokenUrl is the token URL the redirect back picked, if any.
     */
    public function acceptGrant(Connection $connection, array $claims, ?string $tokenUrl = null): ?string
    {
        [$source] = $this->find($connection->provider());
        $reason = match (true) {
            $source instanceof OAuth\TokenEndpointVetoingConnectionSource => $source->acceptGrantFrom($connection, $claims, $tokenUrl),
            $source instanceof OAuth\GrantVetoingConnectionSource => $source->acceptGrant($connection, $claims),
            default => null,
        };

        return $reason === null ? null : (trim($reason) === '' ? 'refused' : trim($reason));
    }

    /**
     * Null when the answering source accepts a new grant after checking it against the service or does not check
     * (OAuth\GrantVerifyingConnectionSource), else its reason. May call the service; exceptions pass through.
     */
    public function verifyGrant(Connection $connection, OAuth\OAuthGrant $grant, ?string $tokenUrl = null): ?string
    {
        [$source] = $this->find($connection->provider());
        $reason = $source instanceof OAuth\GrantVerifyingConnectionSource ? $source->verifyGrant($connection, $grant, $tokenUrl) : null;

        return $reason === null ? null : (trim($reason) === '' ? 'refused' : trim($reason));
    }

    /** Whether the connection's own source declares a token endpoint choice with this redirect-back parameter. */
    public function declaresTokenEndpoint(Connection $connection, string $param): bool
    {
        [$source] = $this->find($connection->provider());

        if (!$source instanceof OAuth\TokenEndpointDeclaringConnectionSource) {
            return false;
        }

        foreach ($source->tokenEndpointChoices() as $choice) {
            if ($choice instanceof OAuth\OAuthEndpointChoice && $choice->param === $param) {
                return true;
            }
        }

        return false;
    }

    /**
     * The redirect-back parameters every registered source declares for its token endpoint choices
     * (OAuth\TokenEndpointDeclaringConnectionSource), with no connection: what the public bounce passes on.
     *
     * @return list<string>
     */
    public function redirectParams(): array
    {
        $out = [];

        foreach ($this->sources as $source) {
            if ($source instanceof OAuth\TokenEndpointDeclaringConnectionSource) {
                foreach ($source->tokenEndpointChoices() as $choice) {
                    if ($choice instanceof OAuth\OAuthEndpointChoice) {
                        $out[$choice->param] = true;
                    }
                }
            }
        }

        return array_keys($out);
    }

    /** Whether this very source answers for the provider. */
    public function answers(ConnectionSource $source, string $provider): bool
    {
        return $this->find($provider)[0] === $source;
    }

    /** @return list<string> */
    public function deleteBlockers(Connection $connection): array
    {
        $out = [];

        foreach ($this->sources as $source) {
            array_push($out, ...$source->deleteBlockers($connection));
        }

        return $out;
    }

    /** @return array{0: ?ConnectionSource, 1: ?ConnectionSchema} */
    private function find(string $provider): array
    {
        foreach ($this->sources as $source) {
            foreach ($source->schemas() as $schema) {
                if ($schema->provider === $provider) {
                    return [$source, $schema];
                }
            }
        }

        return [null, null];
    }
}
