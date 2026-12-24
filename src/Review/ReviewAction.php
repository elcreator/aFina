<?php

namespace Elcreator\aFina\Review;

use Elcreator\aFina\Delivery\Remedy;

/**
 * One decision an operator can take on a review (such as `duplicate` or `both_real`), shown as its own button.
 * Only a source that implements {@see ResolvesWithAction} gets its actions shown and run.
 */
final readonly class ReviewAction
{
    public const MAX_KEY_BYTES = 64;

    public const MAX_INPUTS = 8;

    public bool $needsConfirm;

    /** @var list<ReviewActionInput> */
    public array $inputs;

    /**
     * @param string $key stable ASCII id passed back to resolveWith()
     * @param string $label a translation key of the package (`aExample::global.review_duplicate`) or plain text
     * @param string $confirm a warning shown next to the confirmation (a translation key or plain text), empty for none
     * @param bool $needsConfirm the source flags this action as one that always asks for a confirmation, also when the
     *                           site asks only for flagged ones (`reviews.confirm_all_actions` off); a warning flags it too
     * @param list<ReviewActionInput|array<string, mixed>> $inputs fields the operator fills in; needs ResolvesWithActionInputs
     * @param string|null $permission a manager permission this action needs besides afina_manage, such as afina_refund
     * @param bool $preview the action is shown before it runs and runs only with the token of that preview; needs PreviewsReviewAction
     * @param bool $peopleOnly only a person in the manager runs it; an agent sees it, and previews it if it has a preview.
     *                         A kernel without {@see ReviewSources::FEATURES} `people_only` does not know this
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $confirm = '',
        bool $needsConfirm = false,
        array $inputs = [],
        public ?string $permission = null,
        public bool $preview = false,
        public bool $peopleOnly = false,
    ) {
        if ($permission !== null && preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $permission) !== 1) {
            throw new \InvalidArgumentException('The permission of a review action is a key such as afina_refund.');
        }

        $this->needsConfirm = $needsConfirm || trim($confirm) !== '';

        if (!self::validKey($key)) {
            throw new \InvalidArgumentException('A review action key is 1 to ' . self::MAX_KEY_BYTES . ' ASCII letters, digits, dots, dashes and underscores.');
        }

        if (trim($label) === '') {
            throw new \InvalidArgumentException('A review action needs a label.');
        }

        $list = [];

        foreach (array_values($inputs) as $input) {
            $input = ReviewActionInput::from($input);

            if (isset($list[$input->key])) {
                throw new \InvalidArgumentException("The review action input {$input->key} is listed twice.");
            }

            $list[$input->key] = $input;
        }

        if (count($list) > self::MAX_INPUTS) {
            throw new \InvalidArgumentException('A review action has at most ' . self::MAX_INPUTS . ' inputs.');
        }

        $this->inputs = array_values($list);
    }

    public static function validKey(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9_.\-]{1,' . self::MAX_KEY_BYTES . '}$/D', $key) === 1;
    }

    public function input(string $key): ?ReviewActionInput
    {
        foreach ($this->inputs as $input) {
            if ($input->key === $key) {
                return $input;
            }
        }

        return null;
    }

    /** @param self|array{key: string, label: string, confirm?: string|bool, inputs?: list<ReviewActionInput|array<string, mixed>>, permission?: string, preview?: bool, people_only?: bool} $action `confirm: true` flags the action without a warning text */
    public static function from(self|array $action): self
    {
        if ($action instanceof self) {
            return $action;
        }

        $confirm = $action['confirm'] ?? '';

        return new self((string) ($action['key'] ?? ''), (string) ($action['label'] ?? ''), is_string($confirm) ? $confirm : '', $confirm === true, array_values((array) ($action['inputs'] ?? [])),
            isset($action['permission']) ? (string) $action['permission'] : null, (bool) ($action['preview'] ?? false), (bool) ($action['people_only'] ?? false));
    }

    /** @return array{key: string, label: string, confirm: string, needs_confirm: bool, inputs?: list<array<string, mixed>>, permission?: string, preview?: true, people_only?: true} */
    public function toArray(): array
    {
        $row = ['key' => $this->key, 'label' => Remedy::shown($this->label, 200), 'confirm' => Remedy::shown($this->confirm, 500), 'needs_confirm' => $this->needsConfirm];

        if ($this->inputs !== []) {
            $row['inputs'] = array_map(static fn (ReviewActionInput $i) => $i->toArray(), $this->inputs);
        }

        if ($this->permission !== null) {
            $row['permission'] = $this->permission;
        }

        return $row + ($this->preview ? ['preview' => true] : []) + ($this->peopleOnly ? ['people_only' => true] : []);
    }
}
