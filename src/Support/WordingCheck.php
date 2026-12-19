<?php

namespace Elcreator\aFina\Support;

/**
 * Finds owner-facing text that claims a legal or tax result the software cannot know, in a package's published
 * files or in a generated page, email or export. The rules and the wording to use instead are in docs/wording.md.
 *
 * It looks for claim phrases, not for single words, so "tax rate" or "guarantee" alone never match. It reads
 * English only and cannot judge a claim worded another way: the checklist in the guide is for that.
 */
final class WordingCheck
{
    /** Formats of text(): Markdown (plain text too), HTML or Blade, and PHP (its strings and comments). */
    public const MARKDOWN = 'markdown';
    public const HTML = 'html';
    public const PHP = 'php';

    /** In Markdown, the text between these two comments shows wording not to use. */
    private const EXAMPLES = '<!-- wording:examples -->';
    private const EXAMPLES_END = '<!-- /wording:examples -->';

    private const ADVISER = '(?:accountants?|bookkeepers?|lawyers?|(?:(?:tax|legal|data[- ]protection) )?advis[eo]rs?|tax (?:office|authority))';

    /** A provision, a link or an entry of the register. */
    private const SOURCE = '§\s*\d|\bArt(?:\.|icles?)\s*\d|\bLB-[A-Z]|\b\d{3,4}/(?:19|20)\d\d\b|https?://|legal-basis\.md';

    /**
     * A space stands for any whitespace. `unless` lists what makes the phrase acceptable: `source` (a provision or a
     * link in the same paragraph), `question` (asked, or sent to an adviser), `condition` ("if the law requires").
     */
    private const RULES = [
        'compliance' => [
            'patterns' => [
                '(?:legally|fully|completely|100 ?%|tax|VAT|GDPR|law|accounting)[ -]compliant',
                'compliant with (?:[\w-]+ ){0,4}(?:laws?|legislation|regulations?|rules|GDPR|VAT)',
                'compl(?:y|ies) with (?:all|every|any|the|your|local|EU|tax)(?: [\w-]+){0,3} (?:laws?|legislation|regulations?)',
                '(?:ensur|guarante|certif|assur)(?:e|es|ed|ees|eed|y|ies|ied|ing|eeing) (?:[\w-]+ ){0,4}complian(?:ce|t)',
                'compliance (?:is )?(?:guaranteed|ensured|assured)',
                '(?:keeps?|makes?) (?:you|your [\w-]+|the (?:shop|store|site)) (?:legally )?compliant',
            ],
            'unless' => [],
            'instead' => 'say what the software does (a configured rule, a check that ran) and leave the obligation to an adviser',
        ],
        'certification' => [
            'patterns' => [
                'certified(?! (?:public )?(?:accountant|bookkeeper|tax advis|translat|cop(?:y|ies)|mail))',
                '(?:approved|accredited|endorsed) by (?:[\w-]+ ){0,3}(?:tax|revenue|financial) (?:office|authority|authorities|administration)',
                'PCI(?: DSS)?[ -]compliant',
            ],
            'unless' => ['source'],
            'instead' => 'name who certified what and link the certificate or register, or remove it',
        ],
        'accuracy' => [
            'patterns' => [
                '(?:guaranteed|100 ?%) (?:to be )?(?:accurate|accuracy|correct|error-free)',
                'guarantees? (?:[\w-]+ ){0,3}(?:accurate|accuracy|correct (?:tax|VAT|invoices?|accounting|books))',
                '(?:audit|tax)[ -]proof',
            ],
            'unless' => [],
            'instead' => 'say what was compared with what, and when',
        ],
        'tax' => [
            'patterns' => ['(?:correct|right|proper|accurate) (?:VAT|GST|(?:sales )?tax)(?! (?:ids?|numbers?|office|authority|year|period)\b)'],
            'unless' => ['question'],
            'instead' => 'name where the value comes from ("the rate mapped for the country"), or give the question for the accountant',
        ],
        'legal-result' => [
            'patterns' => ['legally (?:correct|right|valid|safe|sound|sufficient|binding)'],
            'unless' => ['question', 'source'],
            'instead' => 'state the fact that was checked, or give the question for an adviser',
        ],
        'obligation' => [
            'patterns' => [
                '(?:required|prescribed|mandated|demanded) by (?:the )?(?:[\w-]+ )?laws?',
                'legally (?:required|obliged|obligated|mandatory)',
                'law (?:requires|demands|prescribes|obliges|says)',
            ],
            'unless' => ['source', 'question', 'condition'],
            'instead' => 'cite the provision (act, section, link or LB- id) in the same paragraph; for a limit of an API name the API',
        ],
        'adviser' => [
            'patterns' => [
                '(?:replaces?|no need for|no longer needs?) (?:[\w-]+ ){0,2}' . self::ADVISER,
                'no ' . self::ADVISER . ' (?:is )?(?:needed|required|necessary)',
            ],
            'unless' => [],
            'instead' => 'say which work is done and what is still open for the adviser',
        ],
    ];

    /**
     * The claims in the published files of a package: README, CHANGELOG and SECURITY, docs, skills, English language
     * files, config comments, views and the Composer description.
     *
     * @return list<string> `file:line [rule] "phrase": what to write instead`; empty when there are none
     */
    public static function package(string $root): array
    {
        $root = rtrim($root, '/\\');
        $found = [];

        foreach (self::files($root) as $file => $format) {
            $text = (string) file_get_contents($root . '/' . $file);
            $register = $file === 'docs/legal-basis.md';

            if ($register) {
                // An entry cannot be its own source.
                $text = str_replace(['LB-', 'legal-basis.md'], ['Entry ', ''], $text);
            }

            foreach (self::text($text, $format) as $hit) {
                if (!$register || !preg_match('/^(\d+) \[(?:obligation|legal-result)\]/', $hit, $m) || !self::sourcedEntry($text, (int) $m[1])) {
                    $found[] = $file . ':' . $hit;
                }
            }
        }

        $composer = is_file($root . '/composer.json') ? json_decode((string) file_get_contents($root . '/composer.json'), true) : null;

        foreach (self::text((string) ($composer['description'] ?? '')) as $hit) {
            $found[] = 'composer.json description:' . $hit;
        }

        return $found;
    }

    /** The register names a source once per entry. Does the entry around a line have one, or the mark "unverified"? */
    private static function sourcedEntry(string $register, int $line): bool
    {
        $entry = '';

        foreach (self::markdown($register) as [$start, $unit]) {
            if (preg_match('/^\s*#{1,6}\s/', $unit)) {
                if ($start > $line) {
                    break;
                }

                $entry = '';
            }

            $entry .= $unit . "\n";
        }

        return preg_match('/^\s*#{1,6}\s+\W*Entry [A-Z]/', $entry) && preg_match('~' . self::SOURCE . '|(?:\*\*|`)[Uu]nverified\b|\A.*\b[Uu]nverified\b~u', $entry);
    }

    /**
     * The claims in one text, for example a rendered page, an email or an export.
     *
     * @return list<string> `line [rule] "phrase": what to write instead`
     */
    public static function text(string $text, string $format = self::MARKDOWN): array
    {
        $text = str_replace("\r\n", "\n", mb_scrub($text, 'UTF-8'));
        $units = match ($format) {
            self::HTML => self::html($text),
            self::PHP => self::php($text),
            default => self::markdown($text),
        };
        $found = [];

        foreach ($units as [$line, $unit]) {
            foreach (self::claims($unit) as [, $rule, $phrase, $below]) {
                $found[] = ($line + $below) . ' [' . $rule . '] "' . preg_replace('/\s+/', ' ', $phrase) . '": ' . self::RULES[$rule]['instead'];
            }
        }

        return $found;
    }

    /** @return list<array{int, string, string, int}> offset, rule, phrase and the line breaks before it */
    private static function claims(string $unit): array
    {
        $claims = [];
        // No pattern here removes a line break, so lines can be counted in $prose.
        // Link targets count as a source but are not prose. Emphasis may stand inside a phrase ("does **not**").
        $prose = (string) preg_replace(['/\]\([^)\n]*\)/', '/[\[\]*`]|(?<!\w)_+|_+(?!\w)/'], '', $unit);

        foreach (self::RULES as $name => $rule) {
            foreach ($rule['patterns'] as $pattern) {
                preg_match_all('/(?<![\w-])' . str_replace(' ', '\s+', $pattern) . '(?![\w])/iu', $prose, $m, PREG_OFFSET_CAPTURE);

                foreach ($m[0] as [$phrase, $offset]) {
                    $before = substr($prose, 0, $offset);

                    if (!self::negated($before) && !self::accepted($rule['unless'], $unit, $before, substr($prose, $offset))) {
                        $claims[] = [$offset, $name, $phrase, substr_count($before, "\n")];
                    }
                }
            }
        }

        sort($claims);
        $end = 0;

        // Patterns overlap; one finding per place is enough.
        return array_values(array_filter($claims, static function (array $claim) use (&$end): bool {
            $new = $claim[0] >= $end;
            $end = max($end, $claim[0] + strlen($claim[2]));

            return $new;
        }));
    }

    /**
     * "is not certified", "never says one is legally right": the denial stands right before the claim, or before a word
     * for claiming whose object it is. Any other denial ("not slow and ...") leaves the finding.
     */
    private static function negated(string $before): bool
    {
        $denial = '(?:\b(?:not|never|cannot|nor|neither|none|nothing|no\s+(?:package|connector))|n[\'’]t|\bno(?=\s+(?:claim|proof|promise|guarantee)))\b';
        $small = '(?:\s+(?:an?|the|any|this|these|it|its|here|of|to|be|been|is|are|was|were|has|have|can|may|yet|always|necessarily))*';
        $claiming = '\s+(?:certif|guarantee|ensure|assure|promise|claim|pro(?:of|ve)|say|state|mean|imply|implies|decide|determine|know|judge|confirm|check)\w*';
        $object = '(?:(?!\b(?:and|but|yet|while|whereas|because|since|so|though|although|which)\b|\s-\s)[^.,;:!?()|&–—]){0,100}';

        return (bool) preg_match('/' . $denial . $small . '(?:' . $claiming . '\b' . $object . ')?\s*$/iu', $before);
    }

    /** @param list<string> $unless */
    private static function accepted(array $unless, string $unit, string $before, string $rest): bool
    {
        preg_match('/[^.!?]*$/', $before, $start);
        preg_match('/^[^.!?]*[.!?]?/', $rest, $end);
        $sentence = trim($start[0] . $end[0]);

        foreach ($unless as $reason) {
            $accepted = match ($reason) {
                'source' => preg_match('~' . self::SOURCE . '~u', $unit),
                'question' => preg_match('/^(?:is|are|do|does|should|must|which|what|when|who|how|whether)\b.*\?$/isu', $sentence)
                    || preg_match('/\b(?:ask|confirm|check|agree|clarify)\b.{0,40}\b' . str_replace(' ', '\s+', self::ADVISER) . '\b/isu', $sentence),
                'condition' => preg_match('/\b(?:if|when|where|whether|unless|until)\b[^,;:]*$/iu', $start[0]),
                default => false,
            };

            if ($accepted) {
                return true;
            }
        }

        return false;
    }

    /** Paragraphs, list items, table rows and headings. @return list<array{int, string}> first line and text */
    private static function markdown(string $text): array
    {
        $blank = static fn (array $m): string => str_repeat("\n", substr_count($m[0], "\n"));
        $text = (string) preg_replace_callback('/' . preg_quote(self::EXAMPLES, '/') . '.*?' . preg_quote(self::EXAMPLES_END, '/') . '/s', $blank, $text);
        $text = (string) preg_replace_callback('/<!--.*?-->/s', $blank, $text);
        $units = [];
        $open = false;

        foreach (explode("\n", $text) as $i => $line) {
            $starts = preg_match('/^\s*(?:>\s*)*(?:#{1,6}\s|[-*+]\s|\d+[.)]\s|\||```)/', $line);
            $line = (string) preg_replace(['/^\s*(?:>\s?)+/', '~</?[a-z][^>\n]*>~i'], '', $line);

            if (trim($line) === '') {
                $open = false;
            } elseif ($open && !$starts) {
                $units[count($units) - 1][1] .= "\n" . $line;
            } else {
                $units[] = [$i + 1, $line];
                $open = !preg_match('/^\s*#{1,6}\s/', $line);
            }
        }

        return $units;
    }

    /** Text between block tags, and the attributes a reader sees. @return list<array{int, string}> */
    private static function html(string $text): array
    {
        $lines = static fn (string $part): string => str_repeat("\n", substr_count($part, "\n"));
        $text = (string) preg_replace_callback('~<(script|style)\b.*?</\1\s*>|<!--.*?-->|\{\{--.*?--\}\}~is', static fn (array $m): string => $lines($m[0]), $text);
        $seen = [];
        // Blade puts `->` inside tags.
        $text = (string) preg_replace_callback('~</?([a-z][a-z0-9]*)(?:"[^"]*"|\'[^\']*\'|->|[^>"\'])*+>~i', static function (array $m) use (&$seen, $lines, $text): string {
            preg_match_all('/\s(?:title|alt|placeholder|aria-label|content)=(["\'])(.*?)\1/is', $m[0][0], $attributes, PREG_OFFSET_CAPTURE);

            foreach ($attributes[2] as [$value, $offset]) {
                $seen[] = [substr_count($text, "\n", 0, $m[0][1] + $offset) + 1, html_entity_decode($value, ENT_QUOTES | ENT_HTML5)];
            }

            $inline = in_array(strtolower($m[1][0]), ['a', 'abbr', 'b', 'code', 'em', 'i', 'mark', 'small', 'span', 'strong', 'u'], true);
            // The address of a link can be the source of a statement; as a Markdown link it is no prose.
            $href = preg_match('~\shref=["\'](https?://[^"\'\s)]+)~i', $m[0][0], $link) ? '](' . $link[1] . ')' : '';

            return ($inline ? $href : "\x1F") . $lines($m[0][0]);
        }, $text, -1, $count, PREG_OFFSET_CAPTURE);
        $line = 1;

        foreach (explode("\x1F", $text) as $part) {
            $seen[] = [$line, html_entity_decode($part, ENT_QUOTES | ENT_HTML5)];
            $line += substr_count($part, "\n");
        }

        return $seen;
    }

    /** String literals (joined over `.`) and comments (joined over lines). @return list<array{int, string}> */
    private static function php(string $code): array
    {
        $units = [];
        $open = null;

        foreach (\PhpToken::tokenize($code) as $token) {
            if ($token->is([T_COMMENT, T_DOC_COMMENT])) {
                $kind = 'comment';
                $text = (string) preg_replace('~^[ \t]*(?://+|#|/\*+|\*+/?)|\*+/$~m', '', $token->text);
            } elseif ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                $kind = 'string';
                $text = $token->is(T_CONSTANT_ENCAPSED_STRING) ? stripslashes(substr($token->text, 1, -1)) : $token->text;
            } else {
                // One line break joins the lines of a comment; a blank line or any code ends it.
                if (!($token->is(T_WHITESPACE) && substr_count($token->text, "\n") < 2) && !($open === 'string' && $token->text === '.')) {
                    $open = null;
                } elseif ($open !== null && $token->is(T_WHITESPACE)) {
                    $units[count($units) - 1][1] .= $open === 'comment' ? $token->text : str_repeat("\n", substr_count($token->text, "\n"));
                }

                continue;
            }

            if ($open === $kind) {
                $units[count($units) - 1][1] .= $text;
            } else {
                $units[] = [$token->line, $text];
                $open = $kind;
            }
        }

        return $units;
    }

    /** The files package() reads. @return array<string, string> relative path => format */
    public static function files(string $root): array
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $files = [];

        foreach (['README.md', 'CHANGELOG.md', 'SECURITY.md'] as $file) {
            if (is_file($root . '/' . $file)) {
                $files[$file] = self::MARKDOWN;
            }
        }

        foreach (['docs', 'skills', 'lang/en', 'config', 'views', 'resources/lang/en', 'resources/views'] as $dir) {
            if (!is_dir($root . '/' . $dir)) {
                continue;
            }

            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
                $format = match (true) {
                    str_ends_with($path, '.md') => self::MARKDOWN,
                    str_ends_with($path, '.blade.php'), str_ends_with($path, '.html') => self::HTML,
                    str_ends_with($path, '.php') => self::PHP,
                    default => null,
                };

                if ($format !== null) {
                    $files[$path] = $format;
                }
            }
        }

        ksort($files);

        return $files;
    }
}
