<?php

namespace Elcreator\aFina\Setup;

/** Mappings of one domain a connection cannot do without, looked up as MappingRepository::resolve() does. */
final readonly class MappingNeed
{
    /**
     * @param list<string> $keys every source key in use, such as the tax rates of the shop; empty: the keys are not
     *        known beforehand and one mapping of the domain is enough
     * @param string $label translation key or text; the domain when empty
     * @param bool $blocks false when the package does the work without the mapping, with a fallback of its own
     * @param SetupRole $who who knows the right value, such as the accountant for a tax code
     * @param bool $allowDefault whether the package also accepts the mapping of no connection (MappingQuery::$allowDefault)
     */
    public function __construct(
        public string $domain,
        public array $keys = [],
        public string $label = '',
        public bool $blocks = true,
        public SetupRole $who = SetupRole::ACCOUNTANT,
        public string $source = '',
        public bool $allowDefault = false,
    ) {
        if (trim($domain) === '') {
            throw new SetupException('A mapping need names its domain.');
        }
    }
}
