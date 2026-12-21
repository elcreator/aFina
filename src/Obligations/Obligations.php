<?php

namespace Elcreator\aFina\Obligations;

use Elcreator\aFina\Documents\DeadlineStore;
use Elcreator\aFina\Review\ReviewSources;
use Psr\Log\LoggerInterface;

/**
 * The obligations of every source in one read: the kernel's own (deadlines, polls, configuration), those packages
 * registered ({@see ObligationSources}) and every open review ({@see ReviewObligations}). It keeps no copy of any duty;
 * each page is a query of its source, and a person's statement that a duty was done by hand ({@see ObligationMarks})
 * is laid over what the source reports. A source that fails is shown as failed, never as having nothing.
 */
final class Obligations
{
    /** Most duties of one source a reminder looks at. */
    public const FLAGGED_PER_SOURCE = 500;
    /** A ceiling on the pages read for one source, so a source that never ends cannot hold the digest. */
    public const FLAGGED_MAX_PAGES = 400;

    public function __construct(
        private ObligationSources $registered,
        private ReviewSources $reviews,
        private ObligationMarks $marks,
        private DeadlineObligations $deadlines,
        private PollObligations $polls,
        private ConfigurationObligations $configuration,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /** @return array<string, ObligationSource> */
    public function sources(): array
    {
        $all = [DeadlineObligations::KEY => $this->deadlines, PollObligations::KEY => $this->polls, ConfigurationObligations::KEY => $this->configuration] + $this->registered->all();

        foreach ($this->reviews->all() as $source) {
            $adapter = new ReviewObligations($source);
            $all[$adapter->key()] = $adapter;
        }

        return $all;
    }

    /** @return list<array{source: string, label: string}> every source, for a filter */
    public function choices(): array
    {
        $out = [];

        foreach ($this->sources() as $key => $source) {
            $out[] = ['source' => $key, 'label' => $this->label($source, $key)];
        }

        return $out;
    }

    /**
     * The counts of every source that can apply the scope's filters, and the page of the sources asked for.
     *
     * @param string|null $only a source key: the others come without items
     * @return array{sources: list<array<string, mixed>>, outstanding: int, unscoped: list<string>, has_more: bool}
     */
    public function read(ObligationScope $scope, int $page = 1, ?string $only = null, bool $items = true): array
    {
        $out = [];
        $unscoped = [];
        $outstanding = 0;
        $more = false;

        foreach ($this->sources() as $key => $source) {
            if (array_diff(array_keys(array_filter($scope->filters, static fn ($v) => $v !== '')), $source->filters()) !== []) {
                $unscoped[] = $key;

                continue;
            }

            $entry = ['source' => $key, 'label' => $this->label($source, $key), 'counts' => [], 'outstanding' => 0, 'items' => [], 'has_more' => false, 'failed' => false];

            try {
                $entry['counts'] = $this->counted($source, $scope);
                $entry['outstanding'] = array_sum(array_intersect_key($entry['counts'], array_flip(ObligationState::OUTSTANDING)));
                $outstanding += $entry['outstanding'];

                if ($items && ($only === null || $only === $key)) {
                    [$list, $entry['has_more']] = $this->listed($source, $scope, $page);
                    $entry['items'] = array_map(static fn (Obligation $o) => $o->toArray(), $list);
                    $more = $more || $entry['has_more'];
                }
            } catch (\Throwable $e) {
                $entry['failed'] = true;
                $this->logger?->warning('aFina obligation source failed.', ['source' => $key, 'error' => $e::class]);
            }

            if ($only === null || $only === $key) {
                $out[] = $entry;
            }
        }

        return ['sources' => $out, 'outstanding' => $outstanding, 'unscoped' => $unscoped, 'has_more' => $more];
    }

    /**
     * The outstanding duties that are more than merely due, of the sources aFina does not already count as reviews, for a
     * reminder: with the statements of people laid over, so a duty done by hand is not named. At most
     * {@see FLAGGED_PER_SOURCE} of each source that `$skip` does not leave out; a duty it leaves out is read past, not
     * counted, so a duty far down a long list is still reached. A failing source is skipped.
     *
     * @param (\Closure(Obligation): bool)|null $skip true for a duty that need not be returned (named already)
     * @return list<Obligation>
     */
    public function flagged(ObligationScope $scope, ?\Closure $skip = null): array
    {
        $out = [];
        $scope = $scope->withState(ObligationState::FILTER_OUTSTANDING);

        foreach ($this->sources() as $key => $source) {
            if (str_starts_with($key, ObligationSources::REVIEW_PREFIX) || array_diff(array_keys(array_filter($scope->filters)), $source->filters()) !== []) {
                continue;
            }

            try {
                $kept = 0;

                for ($page = 1; $kept < self::FLAGGED_PER_SOURCE && $page <= self::FLAGGED_MAX_PAGES; $page++) {
                    [$items, $more] = $this->listed($source, $scope, $page);

                    foreach ($items as $duty) {
                        if ($duty->state !== ObligationState::DUE && !($skip !== null && $skip($duty)) && $kept < self::FLAGGED_PER_SOURCE) {
                            $out[] = $duty;
                            $kept++;
                        }
                    }

                    if (!$more) {
                        break;
                    }
                }
            } catch (\Throwable $e) {
                $this->logger?->warning('aFina obligation source failed.', ['source' => $key, 'error' => $e::class]);
            }
        }

        return $out;
    }

    /**
     * What still waits across every source, for a badge: no filters. A source that fails is named, never counted as
     * having nothing: the total is then only what the others report.
     *
     * @return array{count: int, failed: list<string>}
     */
    public function outstanding(?ObligationScope $scope = null): array
    {
        $scope ??= new ObligationScope();
        $total = 0;
        $failed = [];

        foreach ($this->sources() as $key => $source) {
            try {
                // reviews may not be marked as done by hand, so their count is the count of what is open
                $total += $source instanceof ReviewObligations ? $source->openCount() : array_sum(array_intersect_key($this->counted($source, $scope), array_flip(ObligationState::OUTSTANDING)));
            } catch (\Throwable $e) {
                $failed[] = $key;
                $this->logger?->warning('aFina obligation source failed.', ['source' => $key, 'error' => $e::class]);
            }
        }

        return ['count' => $total, 'failed' => $failed];
    }

    /**
     * The duty as its source reports it now, with a person's statement laid over; null when the source does not know it.
     *
     * @throws ObligationException for an unknown source
     */
    public function find(string $source, string $ref, ObligationScope $scope): ?Obligation
    {
        $found = ($this->sources()[$source] ?? throw new ObligationException(ObligationException::UNKNOWN, "No obligation source {$source}."))->find($ref, $scope);

        return $found === null ? null : $this->laid([$found])[0];
    }

    /**
     * Records that a person did the duty by hand. Writes nothing to any service and closes nothing in the source.
     *
     * @throws ObligationException when the duty is unknown, is not outstanding any more or is fulfilled already
     */
    public function fulfil(string $source, string $ref, string $actor, ?string $reason, ?string $evidence, ObligationScope $scope): Obligation
    {
        $duty = $this->find($source, $ref, $scope) ?? throw new ObligationException(ObligationException::UNKNOWN, 'The obligation is unknown or gone: open the list again.');

        if (!$duty->outstanding()) {
            throw new ObligationException(ObligationException::STALE, "The obligation is {$duty->state} now: open the list again.");
        }

        if (!$duty->manualAllowed()) {
            throw new ObligationException(ObligationException::REFUSED, 'This duty is dealt with where it comes from: decide its review, or fix the connection setting.');
        }

        if (!$this->marks->fulfil($duty, $actor, $reason, $evidence)) {
            throw new ObligationException(ObligationException::STALE, 'The obligation was fulfilled by hand already.');
        }

        return $this->find($source, $ref, $scope) ?? $duty;
    }

    /** @throws ObligationException when no statement stands for it */
    public function reopen(string $source, string $ref, string $actor, ?string $reason): void
    {
        $this->sources()[$source] ?? throw new ObligationException(ObligationException::UNKNOWN, "No obligation source {$source}.");

        if (!$this->marks->reopen($source, $ref, $actor, $reason)) {
            throw new ObligationException(ObligationException::STALE, 'No statement stands for this obligation: open the list again.');
        }
    }

    /**
     * The source's counts with the statements of people moved from the states the source reports to manually fulfilled.
     *
     * @return array<string, int>
     */
    private function counted(ObligationSource $source, ObligationScope $scope): array
    {
        $counts = array_filter($source->counts($scope));

        foreach ($this->marks->standingOf($source->key()) as $row) {
            $duty = $source->find((string) $row->ref, $scope);

            if ($duty !== null && $duty->outstanding() && $this->matches($duty, $scope)) {
                $counts[$duty->state] = max(0, ($counts[$duty->state] ?? 0) - 1);
                $counts[ObligationState::MANUALLY_FULFILLED] = ($counts[ObligationState::MANUALLY_FULFILLED] ?? 0) + 1;
            }
        }

        return array_filter($counts);
    }

    /**
     * One page of a source, in the scope's states. A duty done by hand is listed under its own state even where the
     * source reports another; those come first, newest statement first, in pages of their own, and then the source's
     * pages, so every page holds at most {@see ObligationSource::PAGE_SIZE} duties and says whether another follows.
     *
     * @return array{0: list<Obligation>, 1: bool}
     */
    private function listed(ObligationSource $source, ObligationScope $scope, int $page): array
    {
        $page = max(1, $page);
        $overlaid = $this->overlaid($source, $scope);
        $pages = intdiv(count($overlaid) + ObligationSource::PAGE_SIZE - 1, ObligationSource::PAGE_SIZE);

        if ($page > $pages) {
            return $this->fromSource($source, $scope, $page - $pages, $overlaid);
        }

        [$ahead] = $this->fromSource($source, $scope, 1, $overlaid);

        return [array_slice($overlaid, ($page - 1) * ObligationSource::PAGE_SIZE, ObligationSource::PAGE_SIZE), $page < $pages || $ahead !== []];
    }

    /**
     * The duties with a standing statement that the source still reports in a state the scope does not ask for, when
     * it asks for the state of a duty done by hand; the statement is laid over each.
     *
     * @return list<Obligation>
     */
    private function overlaid(ObligationSource $source, ObligationScope $scope): array
    {
        $want = $scope->states();

        if (!in_array(ObligationState::MANUALLY_FULFILLED, $want, true)) {
            return [];
        }

        $out = [];

        foreach ($this->marks->standingOf($source->key()) as $row) {
            $duty = $source->find((string) $row->ref, $scope);

            if ($duty !== null && $duty->outstanding() && !in_array($duty->state, $want, true) && $this->matches($duty, $scope)) {
                $out[$duty->key()] = $this->laid([$duty])[0];
            }
        }

        return array_values($out);
    }

    /**
     * @param list<Obligation> $skip duties listed elsewhere already
     * @return array{0: list<Obligation>, 1: bool}
     */
    private function fromSource(ObligationSource $source, ObligationScope $scope, int $page, array $skip): array
    {
        $want = $scope->states();
        $read = $source->page($scope, $page);
        $skipped = array_flip(array_map(static fn (Obligation $o) => $o->key(), $skip));

        return [array_values(array_filter($this->laid($read->items), static fn (Obligation $o) => in_array($o->state, $want, true) && !isset($skipped[$o->key()]))), $read->hasMore];
    }

    /**
     * @param list<Obligation> $items
     * @return list<Obligation>
     */
    private function laid(array $items): array
    {
        $standing = $this->marks->standing(array_map(static fn (Obligation $o) => $o->key(), array_filter($items, static fn (Obligation $o) => $o->outstanding())));

        return array_map(static function (Obligation $o) use ($standing) {
            $row = $standing[$o->key()] ?? null;

            return $row === null || !$o->outstanding() ? $o : $o->fulfilledBy([
                'at' => DeadlineStore::time($row->created_at), 'by' => (string) $row->actor,
                'reason' => $row->reason === null ? null : (string) $row->reason, 'evidence' => $row->evidence === null ? null : (string) $row->evidence,
            ]);
        }, $items);
    }

    private function matches(Obligation $o, ObligationScope $scope): bool
    {
        $fields = ['entity' => $o->legalEntity, 'connection' => $o->connectionId, 'environment' => $o->environment, 'period' => $o->period, 'code' => $o->kind];

        foreach ($scope->filters as $name => $value) {
            if ($value === '') {
                continue;
            }

            // a document may belong to several orders: the query takes any of them, so does the match
            if ($name === 'order' ? $value !== $o->order && !in_array($value, $o->orders, true) : ($fields[$name] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    private function label(ObligationSource $source, string $key): string
    {
        try {
            return $source->label();
        } catch (\Throwable) {
            return $key;
        }
    }
}
