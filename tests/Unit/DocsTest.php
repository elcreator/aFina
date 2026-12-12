<?php

/**
 * The README and the integration guide must not drift from the code: their relative links
 * resolve, and every aFina class, static member, named argument, interface method
 * and method called on an aFina service a code block names exists on this branch. In the prose,
 * `Class::member()` spans, string events, MCP tool names and artisan commands exist too.
 */

/** Markdown files whose links and code blocks are checked: the README and every page of docs/ and docs/integration/. */
define('AFINA_DOCS', array_merge(['README.md'], array_map(
    static fn (string $f): string => substr(str_replace('\\', '/', $f), strlen(str_replace('\\', '/', dirname(__DIR__, 2))) + 1),
    [...(glob(dirname(__DIR__, 2) . '/docs/*.md') ?: []), ...(glob(dirname(__DIR__, 2) . '/docs/integration/*.md') ?: [])],
)));

/** Namespaces whose classes extend optional libraries (eMCP, sCommerce): checked as files, never autoloaded. */
const AFINA_DOCS_OPTIONAL = ['Elcreator\\aFina\\Mcp\\', 'Elcreator\\aFina\\SCommerce\\'];

/** @return array{text: string, blocks: list<array{lang: string, code: string}>} prose without fenced blocks, and the blocks */
function afinaDocsParse(string $file): array
{
    $text = (string) file_get_contents(afinaPath($file));
    $blocks = [];
    $prose = preg_replace_callback('/^[ \t]*```([a-z]*)[ \t]*\n(.*?)^[ \t]*```[ \t]*$/ms', static function (array $m) use (&$blocks): string {
        $blocks[] = ['lang' => $m[1], 'code' => $m[2]];

        return '';
    }, $text);

    return ['text' => (string) $prose, 'blocks' => $blocks];
}

/** GitHub heading anchors of a Markdown file. @return list<string> */
function afinaDocsAnchors(string $path): array
{
    $anchors = [];
    $seen = [];

    foreach (explode("\n", afinaDocsParse($path)['text']) as $line) {
        if (!preg_match('/^#{1,6}\s+(.+?)\s*$/', $line, $m)) {
            continue;
        }

        $slug = preg_replace('/[^\p{L}\p{N}_\- ]/u', '', mb_strtolower(strip_tags(str_replace('`', '', $m[1]))));
        $slug = str_replace(' ', '-', (string) $slug);
        $anchors[] = isset($seen[$slug]) ? $slug . '-' . $seen[$slug] : $slug;
        $seen[$slug] = ($seen[$slug] ?? 0) + 1;
    }

    return $anchors;
}

/** The PHP file PSR-4 maps an aFina class to. */
function afinaDocsFile(string $class): string
{
    return afinaPath('src/' . str_replace('\\', '/', substr($class, strlen('Elcreator\\aFina\\'))) . '.php');
}

function afinaDocsLoadable(string $class): bool
{
    foreach (AFINA_DOCS_OPTIONAL as $prefix) {
        if (str_starts_with($class, $prefix)) {
            return false;
        }
    }

    return true;
}

/** @return array<string, string> short name => aFina class, from the block's `use` lines (indented in a list item too) */
function afinaDocsImports(string $code): array
{
    preg_match_all('/^[ \t]*use\s+(Elcreator\\\\aFina\\\\[A-Za-z0-9_\\\\]+)(?:\s+as\s+(\w+))?;/m', $code, $m, PREG_SET_ORDER);
    $imports = [];

    foreach ($m as $use) {
        $imports[$use[2] ?? '' ?: substr(strrchr('\\' . $use[1], '\\'), 1)] = $use[1];
    }

    return $imports;
}

/** Inline code spans of the prose. @return list<string> */
function afinaDocsSpans(string $file): array
{
    preg_match_all('/`([^`\n]+)`/', afinaDocsParse($file)['text'], $m);

    return $m[1];
}

/** Every aFina class by its PSR-4 name, from the files under src. @return list<string> */
function afinaDocsClasses(): array
{
    static $classes = null;

    if ($classes === null) {
        $classes = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath('src'), FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen(str_replace('\\', '/', afinaPath('src'))) + 1, -4);
                $classes[] = 'Elcreator\\aFina\\' . str_replace('/', '\\', $relative);
            }
        }
    }

    return $classes;
}

/** First captures of $pattern in every file under src, such as `#[Name('...')]` values. @return list<string> */
function afinaDocsDeclared(string $pattern): array
{
    $names = [];

    foreach (afinaDocsClasses() as $class) {
        preg_match_all($pattern, (string) file_get_contents(afinaDocsFile($class)), $m);
        $names = [...$names, ...$m[1]];
    }

    return $names;
}

/** Top-level named arguments of the call whose opening parenthesis is at $open. @return list<string> */
function afinaDocsNamedArguments(string $code, int $open): array
{
    $names = [];
    $depth = 0;
    $length = strlen($code);

    for ($i = $open; $i < $length; $i++) {
        $c = $code[$i];

        if ($c === "'" || $c === '"') {
            // Skip a string literal.
            for ($i++; $i < $length && $code[$i] !== $c; $i++) {
                $i += $code[$i] === '\\' ? 1 : 0;
            }

            continue;
        }

        if ($c === '(' || $c === '[' || $c === '{') {
            $depth++;

            if ($depth === 1 && preg_match('/\G\s*([a-zA-Z_]\w*):(?!:)/', $code, $m, 0, $i + 1)) {
                $names[] = $m[1];
            }
        } elseif ($c === ')' || $c === ']' || $c === '}') {
            if (--$depth === 0) {
                break;
            }
        } elseif ($c === ',' && $depth === 1 && preg_match('/\G\s*([a-zA-Z_]\w*):(?!:)/', $code, $m, 0, $i + 1)) {
            $names[] = $m[1];
        }
    }

    return $names;
}

it('resolves every relative link and heading anchor of the README and the guide', function () {
    $checked = 0;

    foreach (AFINA_DOCS as $doc) {
        preg_match_all('/\]\(([^)\s]+)\)/', afinaDocsParse($doc)['text'], $links);

        foreach ($links[1] as $link) {
            if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $link)) {
                continue;
            }

            [$path, $fragment] = array_pad(explode('#', $link, 2), 2, '');
            $target = $path === '' ? $doc : ltrim(str_replace('\\', '/', dirname($doc) . '/' . $path), './');
            $target = preg_replace('#(^|/)[^/]+/\.\./#', '$1', $target);

            expect(file_exists(afinaPath($target)))->toBeTrue("{$doc}: {$link} points to a missing file");

            if ($fragment !== '') {
                expect(afinaDocsAnchors($target))->toContain($fragment);
            }

            $checked++;
        }
    }

    expect($checked)->toBeGreaterThan(20);
});

it('links every docs page from the README, which keeps no reference sections', function () {
    $readme = (string) file_get_contents(afinaPath('README.md'));

    foreach (AFINA_DOCS as $doc) {
        // The pages of the integration series are linked from its own contents page.
        if ($doc !== 'README.md' && !preg_match('#^docs/integration/(?!README)#', $doc)) {
            expect($readme)->toContain("]({$doc})");
        }
    }

    expect(substr_count($readme, "\n## "))->toBeLessThan(10);
});

it('keeps the README a short feature list linking the docs pages and the videos', function () {
    $readme = (string) file_get_contents(afinaPath('README.md'));
    $lines = substr_count($readme, "\n");

    expect($lines)->toBeGreaterThanOrEqual(120)->toBeLessThanOrEqual(250);
    expect($readme)->toContain("\n## Features\n")->toContain('](docs/videos.md)');
    expect(substr_count($readme, "\n- [", (int) strpos($readme, "\n## Features")))->toBeGreaterThan(15);
    expect(substr_count($readme, 'videoassets/main/evo-shop-demo/'))->toBe(2);
});

it('lists every page of the integration series on its contents page, each with steps and a video section', function () {
    $contents = (string) file_get_contents(afinaPath('docs/integration/README.md'));
    $pages = array_filter(AFINA_DOCS, static fn (string $d) => (bool) preg_match('#^docs/integration/(?!README)#', $d));

    expect(count($pages))->toBe(6);

    foreach ($pages as $page) {
        $text = (string) file_get_contents(afinaPath($page));
        expect($contents)->toContain('](' . basename($page) . ')')
            ->and($text)->toContain("\n## Steps\n")->toContain("\n## Video\n")->toContain("\n## Who this is for\n");
    }

    expect((string) file_get_contents(afinaPath('docs/integration.md')))->toContain('](integration/README.md)')
        ->and(substr_count((string) file_get_contents(afinaPath('docs/integration.md')), "\n"))->toBeLessThan(450);
});

it('names only aFina classes that exist in its code blocks', function () {
    $classes = [];

    foreach (AFINA_DOCS as $doc) {
        foreach (afinaDocsParse($doc)['blocks'] as $block) {
            preg_match_all('/Elcreator\\\\aFina(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+/', $block['code'], $m);
            $classes = [...$classes, ...$m[0]];
        }
    }

    $classes = array_unique($classes);

    foreach ($classes as $class) {
        $short = substr(strrchr($class, '\\'), 1);
        $file = afinaDocsFile($class);

        expect(is_file($file))->toBeTrue("{$class} has no file")
            ->and((string) file_get_contents($file))->toMatch('/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|enum|trait)\s+' . $short . '\b/m');

        if (afinaDocsLoadable($class)) {
            expect(class_exists($class) || interface_exists($class) || enum_exists($class))->toBeTrue("{$class} does not load");
        }
    }

    expect(count($classes))->toBeGreaterThan(30);
});

it('uses only static members, constructor arguments and interface methods that exist', function () {
    $checked = 0;

    foreach (AFINA_DOCS as $doc) {
        foreach (afinaDocsParse($doc)['blocks'] as $block) {
            if ($block['lang'] !== 'php') {
                continue;
            }

            $code = $block['code'];
            $imports = array_filter(afinaDocsImports($code), 'afinaDocsLoadable');

            foreach ($imports as $short => $class) {
                // Static calls and constants: Short::method( and Short::CONSTANT.
                preg_match_all('/(?<![\w\\\\])' . $short . '::(\w+)(\s*\()?/', $code, $members, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

                foreach ($members as $member) {
                    if ($member[1][0] === 'class') {
                        continue;
                    }

                    $call = isset($member[2]) && $member[2][0] !== '';
                    $exists = $call ? method_exists($class, $member[1][0]) : defined($class . '::' . $member[1][0]);
                    expect($exists)->toBeTrue("{$doc}: {$short}::{$member[1][0]} does not exist");
                    $checked++;

                    // Named arguments of a static call: Short::method(name: ...).
                    if ($call) {
                        $parameters = array_map(static fn (ReflectionParameter $p) => $p->getName(), (new ReflectionMethod($class, $member[1][0]))->getParameters());

                        foreach (afinaDocsNamedArguments($code, $member[2][1] + strlen($member[2][0]) - 1) as $name) {
                            expect($parameters)->toContain($name);
                            $checked++;
                        }
                    }
                }

                // Named constructor arguments: new Short(name: ...).
                preg_match_all('/\bnew\s+' . $short . '\s*\(/', $code, $news, PREG_OFFSET_CAPTURE);

                foreach ($news[0] as [$match, $offset]) {
                    $constructor = (new ReflectionClass($class))->getConstructor();
                    $parameters = $constructor === null ? [] : array_map(static fn (ReflectionParameter $p) => $p->getName(), $constructor->getParameters());

                    foreach (afinaDocsNamedArguments($code, $offset + strlen($match) - 1) as $name) {
                        expect($parameters)->toContain($name);
                        $checked++;
                    }
                }
            }

            // Instance calls on a variable typed or resolved as an aFina class: `Short $x`, `$x = app(Short::class)`,
            // `app(Short::class)->method(`. The method exists and takes the named arguments. A variable that stands for
            // more than one class in the block, or is narrowed with instanceof, is left out.
            $receivers = [];
            $typed = [];

            foreach ($imports as $short => $class) {
                $resolve = '(?:app|\$\w+->make|\$this->app->make)\(\s*' . $short . '::class\s*\)';
                $receivers[] = [$resolve, $short, $class];
                preg_match_all('/(?<![\w\\\\])' . $short . '\s+\$(\w+)|\$(\w+)\s*=\s*' . $resolve . '\s*;/', $code, $vars, PREG_SET_ORDER);

                foreach ($vars as $v) {
                    $typed[($v[1] ?? '') !== '' ? $v[1] : $v[2]][$class] = $short;
                }
            }

            foreach ($typed as $var => $classes) {
                if (count($classes) === 1 && !preg_match('/\$' . $var . '\s+instanceof\b/', $code)) {
                    $receivers[] = ['\$' . $var . '\b', reset($classes), array_key_first($classes)];
                }
            }

            foreach ($receivers as [$receiver, $short, $class]) {
                preg_match_all('/' . $receiver . '\s*->(\w+)\s*\(/', $code, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

                foreach ($calls as $call) {
                    $method = $call[1][0];
                    expect(method_exists($class, $method))->toBeTrue("{$doc}: {$short}->{$method}() does not exist");
                    $parameters = array_map(static fn (ReflectionParameter $p) => $p->getName(), (new ReflectionMethod($class, $method))->getParameters());

                    foreach (afinaDocsNamedArguments($code, $call[0][1] + strlen($call[0][0]) - 1) as $name) {
                        expect($parameters)->toContain($name);
                    }

                    $checked++;
                }
            }

            // A class implementing aFina interfaces declares all of their methods.
            preg_match_all('/\bclass\s+\w+\s+implements\s+([\w\s,]+?)\s*\{/', $code, $classes);

            foreach ($classes[1] as $list) {
                foreach (array_map('trim', explode(',', $list)) as $short) {
                    if (!isset($imports[$short]) || !interface_exists($imports[$short])) {
                        continue;
                    }

                    foreach ((new ReflectionClass($imports[$short]))->getMethods() as $method) {
                        expect($code)->toMatch('/function\s+' . $method->getName() . '\s*\(/');
                        $checked++;
                    }
                }
            }
        }
    }

    expect($checked)->toBeGreaterThan(40);
});

it('names only aFina static members, properties and method arguments that exist in the prose', function () {
    $checked = 0;

    foreach (AFINA_DOCS as $doc) {
        foreach (afinaDocsSpans($doc) as $span) {
            preg_match_all('/(?<![\w\\\\])((?:[A-Z]\w*\\\\)*[A-Z]\w*)::(\$?[A-Za-z_]\w*)(\()?/', $span, $refs, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

            foreach ($refs as $ref) {
                [$name, $member] = [$ref[1][0], $ref[2][0]];
                $candidates = array_values(array_filter(afinaDocsClasses(), static fn (string $c) => $c === $name || str_ends_with($c, '\\' . $name)));

                // Classes of other libraries (Schema, Access) and short names that two aFina classes share are left out.
                if (count($candidates) !== 1 || $member === 'class') {
                    continue;
                }

                $class = $candidates[0];
                $call = isset($ref[3]) && $ref[3][0] !== '';

                if (!afinaDocsLoadable($class)) {
                    $pattern = match (true) {
                        $call => '/function\s+' . $member . '\s*\(/',
                        $member[0] === '$' => '/\\' . $member . '\b/',
                        default => '/(?:const\s+(?:\w+\s+)?|case\s+)' . $member . '\b/',
                    };
                    expect((string) file_get_contents(afinaDocsFile($class)))->toMatch($pattern, "{$doc}: {$name}::{$member} does not exist");
                    $checked++;

                    continue;
                }

                $exists = match (true) {
                    $call => method_exists($class, $member),
                    $member[0] === '$' => property_exists($class, substr($member, 1)),
                    default => defined($class . '::' . $member),
                };
                expect($exists)->toBeTrue("{$doc}: {$name}::{$member} does not exist");
                $checked++;

                if ($call) {
                    $parameters = array_map(static fn (ReflectionParameter $p) => $p->getName(), (new ReflectionMethod($class, $member))->getParameters());

                    foreach (afinaDocsNamedArguments($span, $ref[3][1]) as $argument) {
                        expect($parameters)->toContain($argument);
                        $checked++;
                    }
                }
            }
        }
    }

    expect($checked)->toBeGreaterThan(80);
});

it('names only string events, MCP tools and artisan commands that exist in the prose', function () {
    $events = array_values(array_filter((new ReflectionClass(\Elcreator\aFina\Hooks\SoftEvents::class))->getConstants(), 'is_string'));
    $tools = afinaDocsDeclared('/#\[Name\(\'([^\']+)\'\)\]/');
    // Error codes of the manager and MCP answers share the prefix, such as `afina.conflict`.
    $codes = afinaDocsDeclared('/(?:AdminFailure|new self)\(\'(afina\.[a-z_]+)\'/');
    $commands = afinaDocsDeclared('/\$signature\s*=\s*\'([a-z][a-z0-9:-]*)/');
    $checked = 0;

    foreach (AFINA_DOCS as $doc) {
        foreach (afinaDocsSpans($doc) as $span) {
            if (preg_match('/^(?:afina|evo|aCloudflare)\.[A-Z]\w*$/', $span)) {
                expect($events)->toContain($span);
                $checked++;
            } elseif (preg_match('/^afina(?:\.[a-z_]+)+$/', $span)) {
                expect([...$tools, ...$codes])->toContain($span);
                $checked++;
            }

            // `afina:connection:*` stands for a family and is left out.
            preg_match_all('/(?<![\w.-])(afina:[a-z][a-z0-9:-]*[a-z0-9])(?![\w:*-])/', $span, $m);

            foreach ($m[1] as $command) {
                expect($commands)->toContain($command);
                $checked++;
            }
        }
    }

    expect($checked)->toBeGreaterThan(30);
});

/** Dotted keys of the package config; the lists below are leaves, so are groups keyed by data (jurisdictions, kinds, consumer ids). */
function afinaConfigKeys(array $config, string $prefix = ''): array
{
    $leaves = ['documents.retention', 'documents.deadlines.warn_before', 'minimisation.default', 'commerce.customer_fields', 'commerce.payment_kinds'];
    $keys = [];

    foreach ($config as $key => $value) {
        $path = $prefix . $key;

        if (is_array($value) && $value !== [] && !array_is_list($value) && !in_array($path, $leaves, true)) {
            array_push($keys, ...afinaConfigKeys($value, $path . '.'));
        } else {
            $keys[] = $path;
        }
    }

    return $keys;
}

it('lists every config option and every environment variable read in src in the configuration reference', function () {
    $path = afinaPath('docs/configuration.md');
    expect(is_file($path))->toBeTrue();
    $doc = (string) file_get_contents($path);

    foreach (afinaConfigKeys(require afinaPath('config/aFina.php')) as $key) {
        expect($doc)->toContain('`' . $key . '`');
    }

    $names = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(afinaPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && preg_match_all('/(?:getenv|self::env)\(\s*\'([A-Z][A-Z0-9_]+)\'/', (string) file_get_contents($file->getPathname()), $m)) {
            array_push($names, ...$m[1]);
        }
    }

    expect($names)->toContain('AFINA_SECRET');

    foreach (array_unique($names) as $name) {
        expect($doc)->toContain('`' . $name . '`');
    }
});

it('keeps the stable anchor of the switching-a-package-off section and links it from the README and the guide', function () {
    expect(afinaDocsAnchors('docs/operations.md'))->toContain('switching-a-package-off')
        ->and(afinaDocsAnchors('docs/privacy.md'))->toContain('erasure-and-switched-off-packages')
        ->and((string) file_get_contents(afinaPath('README.md')))->toContain('docs/operations.md#switching-a-package-off')
        ->and((string) file_get_contents(afinaPath('docs/integration.md')))->toContain('operations.md#switching-a-package-off');
});
