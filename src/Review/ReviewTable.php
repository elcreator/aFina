<?php

namespace Elcreator\aFina\Review;

use Elcreator\aFina\Delivery\Remedy;
use Elcreator\aFina\Security\SecretMask;

/**
 * Plain rows shown with a review or a preview, such as the lines of an invoice. Shown as they are, without a comparison;
 * cells are masked and cut like the details of a review.
 */
final readonly class ReviewTable
{
    public const MAX_COLUMNS = 12;

    /** More rows are counted and not shown ({@see toArray()} `more_rows`). */
    public const MAX_ROWS = 200;

    /** @var list<list<string|null>> */
    public array $rows;

    /**
     * @param list<string> $columns labels, each a translation key of the package or plain text
     * @param list<list<string|int|null>> $rows a cell for every column; amounts as decimal strings, null for unknown
     * @param string $title a translation key or plain text, empty for none
     */
    public function __construct(public array $columns, array $rows, public string $title = '')
    {
        if ($columns === [] || !array_is_list($columns) || count($columns) > self::MAX_COLUMNS
            || array_filter($columns, static fn ($c) => !is_string($c) || trim($c) === '') !== []) {
            throw new \InvalidArgumentException('A review table has 1 to ' . self::MAX_COLUMNS . ' columns, each with a label.');
        }

        $list = [];

        foreach ($rows as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== count($columns)) {
                throw new \InvalidArgumentException('Every row of a review table is a list with a cell for each column.');
            }

            $list[] = array_map(static fn ($cell) => match (true) {
                $cell === null, is_string($cell) => $cell,
                is_int($cell) => (string) $cell,
                default => throw new \InvalidArgumentException('A cell of a review table is a string or null; pass a number as a decimal string.'),
            }, $row);
        }

        $this->rows = $list;
    }

    /** @return array{columns: list<string>, rows: list<list<string|null>>, title?: string, more_rows?: int} */
    public function toArray(): array
    {
        $more = count($this->rows) - self::MAX_ROWS;

        return [
            'columns' => array_map(static fn (string $c) => Remedy::shown($c, 100), $this->columns),
            'rows' => array_map(static fn (array $row) => array_map(static fn (?string $cell) => $cell === null ? null : SecretMask::redact($cell, 300), $row), array_slice($this->rows, 0, self::MAX_ROWS)),
        ] + (trim($this->title) === '' ? [] : ['title' => Remedy::shown($this->title, 200)]) + ($more > 0 ? ['more_rows' => $more] : []);
    }
}
