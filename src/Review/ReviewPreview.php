<?php

namespace Elcreator\aFina\Review;

use Elcreator\aFina\Delivery\Remedy;

/**
 * What an action would do with the given inputs. It needs a text or a table. Like the details of a review it holds only
 * what is safe to show: an agent reads it too.
 */
final readonly class ReviewPreview
{
    /**
     * @param string $text finished text in the operator's language, or a translation key of the package
     * @param string $version what else the preview rests on and does not show, such as the revision of a row: a preview
     *        with another version is a new one. Never shown
     */
    public function __construct(public string $text = '', public ?ReviewTable $table = null, public string $version = '')
    {
        if (trim($text) === '' && $table === null) {
            throw new \InvalidArgumentException('A preview has a text or a table.');
        }
    }

    /**
     * Lets exactly this be run: another review, action or input, or a preview that reads otherwise now, has another token.
     *
     * @param array<string, string|bool> $inputs as checked
     * @internal
     */
    public function token(string $source, string $id, ReviewAction $action, array $inputs): string
    {
        ksort($inputs);

        return hash('sha256', json_encode([
            $source, $id, $action->key, $action->confirm, $inputs,
            $this->text, $this->table?->title, $this->table?->columns, $this->table?->rows, $this->version,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** @return array{text: string, table?: array<string, mixed>} */
    public function toArray(): array
    {
        return ['text' => Remedy::shown($this->text, 2000)] + ($this->table === null ? [] : ['table' => $this->table->toArray()]);
    }
}
