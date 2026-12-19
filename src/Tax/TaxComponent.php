<?php

namespace Elcreator\aFina\Tax;

use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\Money;

/**
 * One tax of one line, or of one document, as its source stated it. Several apply to one line at once: GST and PST,
 * or VAT and a withheld income tax. What the source did not say is unknown: null, or UNKNOWN for the category and
 * the direction. It is never zero and never guessed, the jurisdiction from a currency least of all.
 *
 * Amounts are signed: a discount or a correction inside a document is negative. Corrections of a document are told
 * by its kind, so a credit note keeps the signs it prints.
 */
final readonly class TaxComponent
{
    /** Tax is charged at `rate`, a reduced rate included. */
    public const STANDARD = 'standard';
    public const ZERO_RATED = 'zero_rated';
    public const EXEMPT = 'exempt';
    /** The customer accounts for the tax. */
    public const REVERSE_CHARGE = 'reverse_charge';
    public const INTRA_COMMUNITY = 'intra_community';
    public const EXPORT = 'export';
    public const OUT_OF_SCOPE = 'out_of_scope';
    /** The customer keeps it back and pays it to the authority. */
    public const WITHHOLDING = 'withholding';
    /** Known to be none of the others, such as a levy per item; `sourceCode` says which. */
    public const OTHER = 'other';
    public const UNKNOWN = 'unknown';
    public const CATEGORIES = [self::STANDARD, self::ZERO_RATED, self::EXEMPT, self::REVERSE_CHARGE, self::INTRA_COMMUNITY, self::EXPORT,
        self::OUT_OF_SCOPE, self::WITHHOLDING, self::OTHER, self::UNKNOWN];

    /** Categories that charge nothing: their amount is zero or unknown. */
    public const UNCHARGED = [self::ZERO_RATED, self::EXEMPT, self::REVERSE_CHARGE, self::INTRA_COMMUNITY, self::EXPORT, self::OUT_OF_SCOPE];

    /** Part of the gross amount. */
    public const ADDED = 'added';
    /** Taken off the gross amount, so less is payable. */
    public const WITHHELD = 'withheld';
    public const DIRECTIONS = [self::ADDED, self::WITHHELD, self::UNKNOWN];

    /** The tax has no percentage, such as a levy per item. An unknown rate is null. */
    public const NO_RATE = 'none';
    public const RATE = '/^\d{1,4}(\.\d{1,6})?$/D';

    /** A country (ISO 3166-1 alpha-2) or its subdivision (ISO 3166-2), such as CA or CA-BC. */
    public const JURISDICTION = '/^[A-Z]{2}(-[A-Z0-9]{1,3})?$/D';

    /**
     * @param string $category a CATEGORIES value
     * @param string $direction ADDED, WITHHELD or UNKNOWN
     * @param string|null $jurisdiction the authority's country or subdivision, only as the source names it
     * @param Money|null $basis what this tax is calculated on; for a tax on a tax it includes the other one
     * @param string|null $rate percent as a decimal string ("21", "9.975"), NO_RATE, or null when unknown
     * @param Money|null $amount the tax, rounded as the source rounded it
     * @param bool|null $included whether the price already contains it; never true for a withheld tax
     * @param string|null $sourceCode the source's own code of the tax (1 to 64 characters)
     */
    public function __construct(
        public string $category,
        public string $direction = self::ADDED,
        public ?string $jurisdiction = null,
        public ?Money $basis = null,
        public ?string $rate = null,
        public ?Money $amount = null,
        public ?bool $included = null,
        public ?TaxExemption $exemption = null,
        public ?string $sourceCode = null,
    ) {
        $errors = array_keys(array_filter([
            'category is one of ' . implode(', ', self::CATEGORIES) => !in_array($category, self::CATEGORIES, true),
            'direction is one of ' . implode(', ', self::DIRECTIONS) => !in_array($direction, self::DIRECTIONS, true),
            'a withholding is withheld, and only a withholding, other or unknown tax is' => $category === self::WITHHOLDING
                ? $direction !== self::WITHHELD : $direction === self::WITHHELD && !in_array($category, [self::OTHER, self::UNKNOWN], true),
            'jurisdiction is an ISO 3166 country or subdivision code, such as CA-BC' => $jurisdiction !== null && preg_match(self::JURISDICTION, $jurisdiction) !== 1,
            'rate is a percent as a decimal string, none or null' => $rate !== null && $rate !== self::NO_RATE && preg_match(self::RATE, $rate) !== 1,
            'basis and amount are in one currency' => $basis !== null && $amount !== null && $basis->currency !== $amount->currency,
            'a category that charges no tax has no amount but zero' => in_array($category, self::UNCHARGED, true) && $amount !== null && $amount->amount_minor !== 0,
            'a withheld tax is not included in the price' => $direction === self::WITHHELD && $included === true,
            'sourceCode is 1 to 64 characters' => $sourceCode !== null && !EventValidator::boundedString($sourceCode, 1, 64),
        ]));

        if ($errors !== []) {
            throw new \InvalidArgumentException('Invalid tax component: ' . implode('; ', $errors) . '.');
        }
    }

    /** A tax that is there, but of which nothing else could be read. */
    public static function unknown(?string $sourceCode = null): self
    {
        return new self(self::UNKNOWN, self::UNKNOWN, sourceCode: $sourceCode);
    }

    /** @param array<string, mixed> $data toArray() output; a member left out is unknown */
    public static function fromArray(array $data): self
    {
        $money = static fn (mixed $m) => $m === null ? null : Money::fromArray((array) $m);

        return new self($data['category'] ?? self::UNKNOWN, $data['direction'] ?? self::UNKNOWN, $data['jurisdiction'] ?? null, $money($data['basis'] ?? null),
            $data['rate'] ?? null, $money($data['amount'] ?? null), $data['included'] ?? null,
            isset($data['exemption']) ? TaxExemption::fromArray($data['exemption']) : null, $data['source_code'] ?? null);
    }

    /**
     * Components a shop stored, in toArray() shape. Null: it stored none. One that cannot be read, or is in another
     * currency, stays in the list as unknown(), so a broken value never passes for a missing tax.
     *
     * @return list<self>|null
     */
    public static function read(mixed $stored, string $currency): ?array
    {
        if ($stored === null) {
            return null;
        }

        if (!is_array($stored) || !array_is_list($stored)) {
            return [self::unknown()];
        }

        return array_map(static function (mixed $item) use ($currency): self {
            // Not "any type will do": weak typing would turn the number 21.0 into the rate "21".
            $typed = is_array($item) && array_filter(['category', 'direction', 'jurisdiction', 'rate', 'source_code'], static fn ($k) => isset($item[$k]) && !is_string($item[$k])) === []
                && (!isset($item['included']) || is_bool($item['included'])) && (!isset($item['exemption']) || is_array($item['exemption']));

            try {
                $component = $typed ? self::fromArray($item) : null;
            } catch (\Throwable) {
                $component = null;
            }

            if ($component !== null && !in_array($component->currency(), [null, $currency], true)) {
                $component = null;
            }

            $code = is_array($item) ? ($item['source_code'] ?? null) : null;

            return $component ?? self::unknown(EventValidator::boundedString($code, 1, 64) ? $code : null);
        }, $stored);
    }

    /**
     * @param array<array-key, mixed>|null $components
     * @throws \InvalidArgumentException not a list of components, or another currency
     */
    public static function assertList(?array $components, ?string $currency = null): void
    {
        foreach ($components ?? [] as $component) {
            if (!$component instanceof self || !array_is_list($components)) {
                throw new \InvalidArgumentException('Tax components are a list of TaxComponent.');
            }

            $own = $component->currency();
            $currency ??= $own;

            if ($own !== null && $own !== $currency) {
                throw new \InvalidArgumentException("Tax components are in the currency of their line or document, {$currency}.");
            }
        }
    }

    public function currency(): ?string
    {
        return ($this->amount ?? $this->basis)?->currency;
    }

    /**
     * The facts the source did not give: `category`, `direction`, `jurisdiction`, `basis`, `rate`, `amount`, `included`.
     *
     * @return list<string>
     */
    public function unknowns(): array
    {
        return array_keys(array_filter([
            'category' => $this->category === self::UNKNOWN,
            'direction' => $this->direction === self::UNKNOWN,
            'jurisdiction' => $this->jurisdiction === null,
            'basis' => $this->basis === null,
            'rate' => $this->rate === null,
            'amount' => $this->amount === null,
            'included' => $this->included === null && $this->direction !== self::WITHHELD,
        ]));
    }

    /**
     * Whether the source said which tax this is: its code and every fact but the amounts. Without one of them two
     * taxes can look alike, such as a county's and a city's at one rate, so alike does not mean the same.
     */
    public function identified(): bool
    {
        return $this->sourceCode !== null && array_diff($this->unknowns(), ['basis', 'amount']) === [];
    }

    /**
     * Everything but the amounts: only identified() components alike in all of it are the same tax and may be summed.
     * Two taxes at 0 % with different treatments are not, "21" and "21.0" are.
     */
    public function identity(): string
    {
        $data = array_diff_key($this->toArray(), ['basis' => 1, 'amount' => 1]);

        if ($this->rate !== null && $this->rate !== self::NO_RATE) {
            [$whole, $fraction] = explode('.', $this->rate) + [1 => ''];
            $data['rate'] = rtrim((ltrim($whole, '0') ?: '0') . '.' . rtrim($fraction, '0'), '.');
        }

        return Jcs::hash($data);
    }

    public function with(?Money $basis, ?Money $amount): self
    {
        return new self($this->category, $this->direction, $this->jurisdiction, $basis, $this->rate, $amount, $this->included, $this->exemption, $this->sourceCode);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'category' => $this->category,
            'direction' => $this->direction,
            'jurisdiction' => $this->jurisdiction,
            'basis' => $this->basis?->toArray(),
            'rate' => $this->rate,
            'amount' => $this->amount?->toArray(),
            'included' => $this->included,
            'exemption' => $this->exemption?->toArray(),
            'source_code' => $this->sourceCode,
        ];
    }

    /** @param list<self>|null $components @return list<array<string, mixed>>|null */
    public static function arrays(?array $components): ?array
    {
        return $components === null ? null : array_map(static fn (self $c) => $c->toArray(), $components);
    }
}
