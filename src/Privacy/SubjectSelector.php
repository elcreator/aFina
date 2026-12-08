<?php

namespace Elcreator\aFina\Privacy;

/** How a data subject is named: local identities and/or external ids (refs link the two). */
final readonly class SubjectSelector
{
    /**
     * @param list<array{type: string, id: string, source?: string}> $locals e.g. customer 42; `source`, such as scommerce,
     *        narrows an order to that shop (without it an order of that type and id in any shop matches)
     * @param list<string> $externals provider ids, guest identities
     */
    public function __construct(public array $locals = [], public array $externals = [], public string $provider = '')
    {
        if ($locals === [] && $externals === []) {
            throw new \InvalidArgumentException('Name the subject by at least one local identity or external id.');
        }

        foreach ([...array_column($locals, 'type'), ...array_column($locals, 'id'), ...array_column($locals, 'source'), ...$externals] as $value) {
            if (!is_string($value) || $value === '') {
                throw new \InvalidArgumentException('Subject identifiers are non-empty strings.');
            }
        }
    }

    /**
     * @param list<string> $locals `type:id`
     * @param list<string> $externals
     */
    public static function parse(array $locals, array $externals, string $provider = ''): self
    {
        $parsed = [];

        foreach ($locals as $local) {
            [$type, $id] = array_pad(explode(':', $local, 2), 2, '');
            $parsed[] = ['type' => $type, 'id' => $id];
        }

        return new self($parsed, array_values($externals), $provider);
    }
}
