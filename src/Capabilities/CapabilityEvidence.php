<?php

namespace Elcreator\aFina\Capabilities;

use Elcreator\aFina\Documents\DocumentDates;

/** What backs a capability: where it is described, the test that shows it and what that test ran against. */
final readonly class CapabilityEvidence
{
    /** The test talks to a fake or to nothing outside the package. */
    public const SIMULATED = 'simulated';
    public const SANDBOX = 'sandbox';
    public const LIVE = 'live';

    /**
     * @param string $source an https address, or a file of the package such as `docs/refunds.md#partial-refunds`
     * @param string $test a test of the package as `tests/Unit/RefundsTest.php::name of the test`
     * @param list<string> $testedVersions what it ran with, such as `Dolibarr 20.0.2`
     * @param string $testedOn calendar date of the last run that counts
     * @param string $against SIMULATED, SANDBOX or LIVE
     */
    public function __construct(
        public string $source,
        public string $test,
        public array $testedVersions,
        public string $testedOn,
        public string $against = self::SIMULATED,
    ) {
        if (!self::address($source) && !self::file($source)) {
            throw new InvalidCapabilityException('A capability needs a source: an https address or a file of the package.');
        }

        [$file, $name] = array_pad(explode('::', $test, 2), 2, '');

        if (!self::file($file) || !str_ends_with($file, '.php') || trim($name) === '') {
            throw new InvalidCapabilityException('A capability needs a reproducible test, written as tests/Unit/SomeTest.php::name of the test.');
        }

        if ($testedVersions === [] || !array_is_list($testedVersions) || array_filter($testedVersions, static fn ($v) => !is_string($v) || trim($v) === '') !== []) {
            throw new InvalidCapabilityException('A capability names the versions it was tested with.');
        }

        if (!DocumentDates::date($testedOn)) {
            throw new InvalidCapabilityException('The day of a capability test is a calendar date Y-m-d.');
        }

        if (!in_array($against, [self::SIMULATED, self::SANDBOX, self::LIVE], true)) {
            throw new InvalidCapabilityException('A capability was tested against simulated, sandbox or live.');
        }
    }

    public static function address(string $value): bool
    {
        return preg_match('~^https://[^\s/?#@]+(?:[/?#]\S*)?$~D', $value) === 1;
    }

    /** A path inside the package: relative, without `..` and without a drive or scheme. */
    private static function file(string $value): bool
    {
        return preg_match('~^[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*(?:#\S+)?$~D', $value) === 1
            && !in_array('..', explode('/', explode('#', $value)[0]), true);
    }
}
