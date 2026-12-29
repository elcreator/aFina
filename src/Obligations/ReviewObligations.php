<?php

namespace Elcreator\aFina\Obligations;

use Elcreator\aFina\Review\ResolvesWithAction;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewLink;
use Elcreator\aFina\Review\ReviewSource;
use Elcreator\aFina\Review\ShowsReviewCase;

/**
 * Every open review of a {@see ReviewSource} is a duty somebody has to decide: `overdue` once its deadline day (a
 * calendar date, read in the shop's time zone) is past, `blocked` while a decision already taken waits for something
 * outside (`pending`), `due` otherwise. The review keeps its own decisions and its own list; this only reads it, so a
 * review closed there is gone here, and a duty fulfilled by hand here leaves the review open there.
 *
 * A review has no scope but its code, so any other filter leaves it out. Its facts may hold amounts: they are shown
 * only with the permission for amounts.
 */
final class ReviewObligations implements ObligationSource
{
    /** Pages read to classify states: the rest of a longer queue is counted as `unknown`, not guessed. */
    public const SCAN_PAGES = 10;

    public function __construct(private ReviewSource $source)
    {
    }

    public static function keyOf(ReviewSource $source): string
    {
        return ObligationSources::REVIEW_PREFIX . $source->key();
    }

    public function key(): string
    {
        return self::keyOf($this->source);
    }

    public function label(): string
    {
        return $this->source->label();
    }

    /** Every open review is an outstanding duty, so a badge needs no more than their number. */
    public function openCount(): int
    {
        return max(0, $this->source->openCount(null));
    }

    public function filters(): array
    {
        return ['code'];
    }

    public function counts(ObligationScope $scope): array
    {
        $open = max(0, $this->source->openCount(null));
        $counts = [];
        $seen = 0;

        $code = $this->code($scope);
        $today = $scope->today();

        // Past the scanned pages a longer queue is counted as `unknown` without a state: from the open count when nothing
        // narrows it, by reading on when a code does, as only the source knows how many reviews match a code.
        for ($page = 1; $seen < $open && ($code !== [] || $page <= self::SCAN_PAGES); $page++) {
            $items = $this->source->open($page, $code);

            foreach ($items as $item) {
                $state = $page <= self::SCAN_PAGES ? $this->state($item, $today) : ObligationState::UNKNOWN;
                $counts[$state] = ($counts[$state] ?? 0) + 1;
            }

            $seen += count($items);

            if (count($items) < ReviewSource::PAGE_SIZE) {
                break;
            }
        }

        if ($code === [] && $open > $seen) {
            $counts[ObligationState::UNKNOWN] = ($counts[ObligationState::UNKNOWN] ?? 0) + $open - $seen;
        }

        return $counts;
    }

    public function page(ObligationScope $scope, int $page): ObligationPage
    {
        $items = array_slice($this->source->open(max(1, $page), $this->code($scope)), 0, ReviewSource::PAGE_SIZE);
        $want = $scope->states();
        $today = $scope->today();

        return new ObligationPage(
            array_values(array_filter(array_map(fn (ReviewItem $item) => $this->obligation($item, $scope, $today), $items), static fn (Obligation $o) => in_array($o->state, $want, true))),
            count($items) >= ReviewSource::PAGE_SIZE,
        );
    }

    public function find(string $ref, ObligationScope $scope): ?Obligation
    {
        if ($this->source instanceof ResolvesWithAction) {
            $item = $this->source->find($ref);

            return $item === null ? null : $this->obligation($item, $scope, $scope->today());
        }

        for ($page = 1; $page <= self::SCAN_PAGES; $page++) {
            $items = $this->source->open($page);

            foreach ($items as $item) {
                if ($item->id === $ref) {
                    return $this->obligation($item, $scope, $scope->today());
                }
            }

            if (count($items) < ReviewSource::PAGE_SIZE) {
                break;
            }
        }

        return null;
    }

    /** @return array{code?: string} */
    private function code(ObligationScope $scope): array
    {
        return ($code = $scope->filter('code')) === null ? [] : ['code' => $code];
    }

    private function state(ReviewItem $item, string $today): string
    {
        return match (true) {
            $item->pending !== '' => ObligationState::BLOCKED,
            $item->deadline !== null && $item->deadline < $today => ObligationState::OVERDUE,
            default => ObligationState::DUE,
        };
    }

    private function obligation(ReviewItem $item, ObligationScope $scope, string $today): Obligation
    {
        $shown = $item->toArray();
        $key = $this->source->key();
        $own = $this->source instanceof ShowsReviewCase ? '&case=' . rawurlencode($item->id) : '';
        $links = [new ReviewLink('aFina::global.obligation_link_review', '?tab=reviews&source=' . rawurlencode($key) . $own), ...$item->links];

        return new Obligation(
            source: $this->key(),
            ref: $item->id,
            kind: $item->code,
            title: $shown['title'],
            state: $this->state($item, $today),
            origin: 'aFina::global.obligation_origin_review',
            dueDate: $item->deadline,
            period: $item->deadline === null ? null : substr($item->deadline, 0, 7),
            links: array_slice($links, 0, Obligation::MAX_LINKS),
            review: ['source' => $key, 'id' => $item->id],
            remedy: $shown['remedy'] !== '' ? $shown['remedy'] : ($shown['pending'] ?? ''),
            details: ['subject' => $shown['subject'], 'opened_at' => $shown['created_at'], 'consequence' => $shown['consequence'] ?? null] + ($scope->amounts ? $shown['details'] : []),
        );
    }
}
