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

    public function text(string $text): string
    {
        $known = self::maskable($text, $this->secrets);

        return $known === null ? SecretMask::MASK : SecretMask::redact(SecretMask::scrub($text, $known), 500);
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
                $out[$this->text((string) $key)] = is_string($value) ? $this->text($value) : $value;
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
