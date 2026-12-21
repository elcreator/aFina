<?php

namespace Elcreator\aFina\Guidance;

/**
 * What an owner needs to know to choose a setting, beside its short `help` line. Texts are translation keys (any
 * namespace) or plain text; everything but the question is optional. It is shown, never stored with the setting.
 */
final readonly class SettingHelp
{
    private const TEXTS = ['question', 'why', 'advice', 'consequences', 'later'];

    /** @var array<array-key, string> */
    public array $choices;

    /** @var list<SettingId> */
    public array $related;

    /** @var list<WorkedExample> */
    public array $examples;

    /** @var list<GuidanceTopic> */
    public array $topics;

    /**
     * @param string $question what the owner decides, as a plain question
     * @param string $why why it matters
     * @param array<array-key, string> $choices what each value does, by value (`1` and `0` for a checkbox)
     * @param string $advice what the software cannot know, and whom to ask
     * @param string $consequences what changing it later does, and does not do, to what exists already
     * @param string $later what goes on while the decision is open; '' shows the general text
     * @param list<SettingId|string> $related ids of settings to look at together
     * @param list<WorkedExample|string|array<string, string>> $examples see WorkedExample::from()
     * @param list<GuidanceTopic|string> $topics what it decides, such as `invoice/sale`: the guidance for it is shown beside the setting
     */
    public function __construct(
        public string $question,
        public string $why = '',
        array $choices = [],
        public string $advice = '',
        public string $consequences = '',
        public string $later = '',
        array $related = [],
        array $examples = [],
        array $topics = [],
    ) {
        if (trim($question) === '') {
            throw new GuidanceException('The help of a setting starts with a question.');
        }

        foreach ($choices as $text) {
            if (!is_string($text)) {
                throw new GuidanceException('The help of a setting explains each choice with a text by its value.');
            }
        }

        $this->choices = $choices;
        $this->related = array_map(static fn (mixed $id) => match (true) {
            $id instanceof SettingId => $id,
            is_string($id) => SettingId::parse($id),
            default => throw new GuidanceException('A related setting is named by its id.'),
        }, array_values($related));
        $this->examples = array_map(WorkedExample::from(...), array_values($examples));
        $this->topics = array_map(static fn (mixed $topic) => match (true) {
            $topic instanceof GuidanceTopic => $topic,
            is_string($topic) => GuidanceTopic::parse($topic),
            default => throw new GuidanceException('A topic is an accounting area and a transaction type, such as invoice/sale.'),
        }, array_values($topics));
    }

    /** The form a manifest holds: the constructor's arguments as a map of plain data. Null stays null. */
    public static function from(mixed $data): ?self
    {
        if ($data === null || $data instanceof self) {
            return $data;
        }

        $lists = ['choices', 'related', 'examples', 'topics'];

        if (!is_array($data) || array_diff(array_keys($data), [...self::TEXTS, ...$lists]) !== []) {
            throw new GuidanceException('The help of a setting is a map of ' . implode(', ', [...self::TEXTS, ...$lists]) . '.');
        }

        foreach ($data as $name => $value) {
            if (in_array($name, $lists, true) ? !is_array($value) : !is_string($value)) {
                throw new GuidanceException("The help of a setting has a wrong {$name}.");
            }
        }

        return new self(...$data + ['question' => '']);
    }

    /** @return array<string, mixed> only the parts that are set */
    public function toArray(): array
    {
        return array_filter([
            'question' => $this->question,
            'why' => $this->why,
            'choices' => $this->choices,
            'advice' => $this->advice,
            'consequences' => $this->consequences,
            'later' => $this->later,
            'related' => array_map(strval(...), $this->related),
            'examples' => array_map(static fn (WorkedExample $e) => $e->toArray(), $this->examples),
            'topics' => array_map(strval(...), $this->topics),
        ], static fn (mixed $part) => $part !== '' && $part !== []);
    }
}
