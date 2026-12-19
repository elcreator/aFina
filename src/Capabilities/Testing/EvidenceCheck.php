<?php

namespace Elcreator\aFina\Capabilities\Testing;

use Elcreator\aFina\Capabilities\CapabilityDeclaration;
use Elcreator\aFina\Capabilities\CapabilityEvidence;

/**
 * For a package's test suite: whether the files and tests its declaration names exist, so that a renamed test
 * cannot leave a claim without evidence. The registry cannot check it, as installed packages may carry no tests.
 */
final class EvidenceCheck
{
    /** @return list<string> what is missing; empty when every reference resolves */
    public static function missing(CapabilityDeclaration $declaration, string $packageRoot): array
    {
        $out = [];
        $legal = (string) @file_get_contents($packageRoot . '/docs/legal-basis.md');

        foreach ($declaration->capabilities as $c) {
            if ($c->evidence === null) {
                continue;
            }

            $line = "{$c->entity->value}/{$c->transaction->value}/{$c->jurisdiction}";
            $source = explode('#', $c->evidence->source)[0];

            if (!CapabilityEvidence::address($c->evidence->source) && !is_file($packageRoot . '/' . $source)) {
                $out[] = "{$line}: {$source}";
            }

            [$file, $name] = explode('::', $c->evidence->test, 2);
            $code = is_file($packageRoot . '/' . $file) ? (string) file_get_contents($packageRoot . '/' . $file) : '';
            $quoted = preg_quote(addcslashes($name, "'"), '/');

            if (preg_match("/\\b(?:it|test)\\(\\s*(['\"])(?:{$quoted}|" . preg_quote($name, '/') . ")\\1|\\bfunction\\s+{$quoted}\\s*\\(/u", $code) !== 1) {
                $out[] = "{$line}: {$c->evidence->test}";
            }
        }

        foreach ($declaration->requirements as $r) {
            if (preg_match('/^#{2,4} ' . preg_quote($r->id, '/') . '\b(?!-)/m', $legal) !== 1) {
                $out[] = "docs/legal-basis.md: {$r->id}";
            }
        }

        return $out;
    }
}
