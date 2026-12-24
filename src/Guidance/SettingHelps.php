<?php

namespace Elcreator\aFina\Guidance;

use Elcreator\aFina\Connections\ConnectionField;
use Elcreator\aFina\Connections\ConnectionSources;
use Elcreator\aFina\Support\Label;
use Illuminate\Container\Container;

/**
 * The help of settings by their id: what connection fields declare, and what packages add for mapping domains, for
 * questions of their own and for fields declared without help. Reading it stores nothing and calls no service. A package
 * adds its own from its service provider:
 *
 *     $this->callAfterResolving(SettingHelps::class, fn (SettingHelps $helps) => $helps->add(SettingId::mapping('example', 'tax_code'), $help, $label));
 */
final class SettingHelps
{
    /** The worked examples of aFina itself, shown on the connections and mappings tabs. */
    public const EXAMPLES = 'question:afina.worked_examples';

    /** @var array<string, array{id: SettingId, help: SettingHelp, label: string}> */
    private array $helps = [];

    public function __construct()
    {
        $this->add(self::EXAMPLES, new SettingHelp('aFina::guidance.examples_question', 'aFina::guidance.examples_why', examples: WorkedExample::TYPES,
            topics: ['invoice/sale', 'adjustment/refund']));
    }

    /**
     * @param SettingHelp|array<string, mixed> $help
     * @param string $label the setting's name for links from other help: a translation key or plain text
     */
    public function add(SettingId|string $id, SettingHelp|array $help, string $label = ''): void
    {
        $id = is_string($id) ? SettingId::parse($id) : $id;
        $this->helps[(string) $id] = ['id' => $id, 'help' => SettingHelp::from($help) ?? throw new GuidanceException('The help is missing.'), 'label' => $label];
    }

    /** Added help first, then what the connection field declares; null when the setting has none. */
    public function find(SettingId|string $id): ?SettingHelp
    {
        $id = is_string($id) ? SettingId::parse($id) : $id;

        return $this->helps[(string) $id]['help'] ?? $this->field($id)?->guide;
    }

    /** The setting's name in the reader's language; '' for one no installed package declares. */
    public function label(SettingId|string $id): string
    {
        $id = is_string($id) ? SettingId::parse($id) : $id;
        $field = $this->field($id);

        return $this->text($this->helps[(string) $id]['label'] ?? '') ?: ($field === null ? '' : $this->text($field->label, $field->key));
    }

    /**
     * Texts and computed examples for a screen, in the reader's language: the data of the view
     * `aFina::manager.partials.setting-help`. Null without help, or while its question has no text.
     *
     * @return ?array{id: string, anchor: string, question: string, why: string, choices: list<array{value: string, text: string, stores?: string}>, advice: string,
     *     consequences: string, later: string, related: list<string>, examples: list<array{title: string, lines: list<string>}>, guidance: ?array<string, mixed>}
     */
    public function view(SettingId|string $id): ?array
    {
        $id = is_string($id) ? SettingId::parse($id) : $id;

        return $this->render($id, $this->find($id), $this->field($id)?->type === 'bool');
    }

    /**
     * The help of a field the caller holds already: view() without looking its schema up.
     *
     * @return ?array<string, mixed>
     */
    public function ofField(SettingId $id, ConnectionField $field): ?array
    {
        return $this->render($id, $this->helps[(string) $id]['help'] ?? $field->guide, $field->type === 'bool');
    }

    private function render(SettingId $id, ?SettingHelp $help, bool $checkbox): ?array
    {
        $question = $help === null ? '' : $this->text($help->question);

        if ($help === null || $question === '') {
            return null;
        }

        $choices = [];

        foreach ($help->choices as $value => $text) {
            $name = match ($checkbox ? (string) $value : '') {
                '1' => $this->text('aFina::guidance.choice_yes'),
                '0' => $this->text('aFina::guidance.choice_no'),
                default => (string) $value,
            };
            // What a checkbox stores, where its name is shown.
            $choices[] = ['value' => $name, 'text' => $this->text($text)] + ($checkbox ? ['stores' => (string) $value] : []);
        }

        return [
            'id' => (string) $id,
            'anchor' => $id->anchor(),
            'question' => $question,
            'why' => $this->text($help->why),
            'choices' => array_values(array_filter($choices, static fn (array $c) => $c['text'] !== '')),
            'advice' => $this->text($help->advice),
            'consequences' => $this->text($help->consequences),
            // Examples alone ask for no decision, so there is none to put off.
            'later' => $this->text($help->later) ?: ($help->advice === '' && $help->choices === [] ? '' : $this->text('aFina::guidance.later_default')),
            'related' => array_values(array_filter(array_map($this->label(...), $help->related))),
            'examples' => array_map($this->example(...), $help->examples),
            'guidance' => $help->topics === [] ? null : Container::getInstance()->make(GuidanceView::class)->of($help->topics),
        ];
    }

    /**
     * The help packages added for the mapping domains of a provider.
     *
     * @return list<array<string, mixed>> as view() gives it, with the `domain`
     */
    public function mappings(string $provider): array
    {
        $out = [];

        foreach ($this->helps as ['id' => $id]) {
            if ($id->kind === SettingId::MAPPING && $id->owner === $provider && ($view = $this->view($id)) !== null) {
                $out[] = $view + ['domain' => $id->key];
            }
        }

        return $out;
    }

    /** @return array{title: string, lines: list<string>} */
    private function example(WorkedExample $example): array
    {
        $lines = [];

        foreach ($example->lines() as $key => $amounts) {
            $lines[] = $this->text('aFina::guidance.' . $key, '', $amounts);
        }

        return [
            'title' => $this->text('aFina::guidance.' . ($example->taxed() ? 'example_rate' : 'example_amounts'), '', ['rate' => $example->rate]),
            'lines' => array_values(array_filter($lines)),
        ];
    }

    private function field(SettingId $id): ?ConnectionField
    {
        if ($id->kind !== SettingId::CONNECTION) {
            return null;
        }

        $path = explode('.', $id->key);
        $field = Container::getInstance()->make(ConnectionSources::class)->schema($id->owner)?->field((string) array_shift($path));

        foreach ($path as $key) {
            $inner = $field === null ? [] : ($field->items->fields ?? $field->fields);
            $field = array_values(array_filter($inner, static fn ($f) => $f->key === $key))[0] ?? null;
        }

        return $field;
    }

    /** @param array<string, string> $replace */
    private function text(string $key, string $fallback = '', array $replace = []): string
    {
        return Label::resolve(Container::getInstance(), $key, $fallback, $replace);
    }
}
