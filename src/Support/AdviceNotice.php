<?php

namespace Elcreator\aFina\Support;

/**
 * The notice that examples and settings of aFina are not professional advice: a short summary for screens
 * that ask for a decision, and the full text. Texts come from lang/en, so reading is free of network calls,
 * dialogs and state: it neither changes a setting nor records an approval.
 *
 * A connector calls `AdviceNotice::for($translator)` (any object with Laravel's `get()`, or null for English)
 * and shows `summary()` beside its own decision, linking to `anchor()` where the manager page carries the full text.
 */
final class AdviceNotice
{
    /** Raise it when the meaning of the text changes, so an export shows which wording it carried. */
    public const VERSION = '1';

    /** The `id` of the full text on the manager page: a stable link target. */
    public const ANCHOR = 'afina-advice-notice';

    /** The full text outside the manager, for connector documentation and offline use. */
    public const DOCS = 'docs/professional-advice.md';

    private const PARAGRAPHS = ['advice_notice_p1', 'advice_notice_p2', 'advice_notice_p3', 'advice_notice_p4'];

    /** @var array<string, string>|null */
    private static ?array $english = null;

    private function __construct(private readonly ?object $translator)
    {
    }

    public static function for(?object $translator = null): self
    {
        return new self($translator);
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function anchor(): string
    {
        return self::ANCHOR;
    }

    public function title(): string
    {
        return $this->text('advice_notice_title');
    }

    public function summary(): string
    {
        return $this->text('advice_notice_summary');
    }

    /** @return list<string> */
    public function paragraphs(): array
    {
        return array_map($this->text(...), self::PARAGRAPHS);
    }

    /** Title, summary and paragraphs as plain text, with the version: for an exported questionnaire or a mail. */
    public function plain(): string
    {
        return $this->title() . ' (version ' . self::VERSION . ")\n\n" . implode("\n\n", [$this->summary(), ...$this->paragraphs()]) . "\n";
    }

    /** The manager's language when it has the key, else English; never the bare key. */
    private function text(string $key): string
    {
        $full = 'aFina::global.' . $key;

        if ($this->translator !== null) {
            foreach ([null, 'en'] as $locale) {
                $found = $this->translator->get($full, [], $locale);

                if (is_string($found) && $found !== $full) {
                    return $found;
                }
            }
        }

        self::$english ??= (array) require dirname(__DIR__, 2) . '/lang/en/global.php';

        return (string) (self::$english[$key] ?? '');
    }
}
