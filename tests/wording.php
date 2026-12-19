<?php

/**
 * Checks the wording of a package without a test suite: php tests/wording.php [path to the package]
 * Prints the claims docs/wording.md does not allow and exits with 1 when there are any.
 */

require __DIR__ . '/../src/Support/WordingCheck.php';

$root = $argv[1] ?? dirname(__DIR__);

if (!is_dir($root)) {
    fwrite(STDERR, "No such directory: {$root}\n");
    exit(2);
}

$files = count(Elcreator\aFina\Support\WordingCheck::files($root));
$found = Elcreator\aFina\Support\WordingCheck::package($root);
echo implode('', array_map(static fn (string $hit): string => $hit . "\n", $found)), count($found), " unsupported claims in {$files} files.\n";
exit($found === [] ? 0 : 1);
