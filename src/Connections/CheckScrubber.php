<?php

namespace Elcreator\aFina\Connections;

use Elcreator\aFina\Security\SecretMask;

/**
 * Cleans what a connection check answered before it is stored or shown: the stored credential values of the connection
 * and secret-looking text. A text holding a value too short to mask is withheld as a whole.
 */
final class CheckScrubber
{
    /** @var list<string> */
    private array $secrets = [];

    /** The credentials as they are now could not be read, so no text can be cleared. */
    private bool $unread = false;

    /** @param array<array-key, mixed> $secrets the credentials of the connection */
    public function add(#[\SensitiveParameter] array $secrets): self
    {
        // The granted scope is no secret, and a short one such as `api` would withhold ordinary answers.
        if (strlen((string) ($secrets[OAuth\OAuthCredentials::SCOPE] ?? '')) < 4) {
            unset($secrets[OAuth\OAuthCredentials::SCOPE]);
        }

        array_push($this->secrets, ...array_values($secrets));

        return $this;
    }

    /**
     * Adds the credentials stored now, after the check: it may have been given new ones, which its answer can hold,
     * while it can just as well name the ones it replaced.
     */
    public function addStored(ConnectionRepository $connections, string $id): self
    {
        try {
            $this->add($connections->get($id)->hasCredentials() ? $connections->credentials($id) : []);
        } catch (\Throwable) {
            $this->unread = true;
        }

        return $this;
    }

    public function text(string $text): string
    {
        if ($this->unread && $text !== '') {
            return SecretMask::MASK;
        }

        $known = self::maskable($text, $this->secrets);

        return $known === null ? SecretMask::MASK : SecretMask::redact(SecretMask::scrub($text, $known), 500);
    }

    /** For an account or environment name: only stored values are masked, as a long one is no secret for its length. */
    public function identifier(string $text): string
    {
        $known = $this->unread ? null : self::maskable($text, $this->secrets);

        return $known === null ? SecretMask::MASK : SecretMask::scrub($text, $known);
    }

    /**
     * @param array<array-key, mixed> $checks
     * @return array<string, scalar|null>
     */
    public function checks(array $checks): array
    {
        $out = [];

        foreach ($checks as $key => $value) {
            if (is_scalar($value) || $value === null) {
                // A name aFina itself reads the outcome from.
                $out[$key === 'reachable' ? $key : $this->text((string) $key)] = is_string($value) ? $this->text($value) : $value;
            }
        }

        return $out;
    }

    /**
     * The stored values to mask in $text, longest first; null when it holds one too short to mask, so it must not be shown.
     *
     * @param array<array-key, mixed> $secrets
     * @return list<string>|null
     */
    public static function maskable(string $text, #[\SensitiveParameter] array $secrets): ?array
    {
        $values = [];

        foreach ($secrets as $value) {
            $value = is_scalar($value) ? (string) $value : '';

            if ($value === '') {
                continue;
            }

            if (strlen($value) >= 4) {
                $values[] = $value;
            } elseif (str_contains($text, $value)) {
                return null;
            }
        }

        usort($values, static fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $values;
    }
}
