<?php

namespace Elcreator\aFina\Manager;

/** A tab another package adds to the aFina module (PackageTabs). */
final readonly class PackageTab
{
    /**
     * @param string $label a translation key of the package (`aExample::global.tab_plans`) or plain text
     * @param \Closure(array<string, string>, Ui): string $render the tab's HTML; the package escapes what it shows
     * @param list<string> $filters query parameters the tab keeps in its links and gets in $render
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $permission,
        public \Closure $render,
        public array $filters = [],
    ) {
    }
}
