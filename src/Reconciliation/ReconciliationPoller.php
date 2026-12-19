<?php

namespace Elcreator\aFina\Reconciliation;

use Elcreator\aFina\Checkpoints\Checkpoint;
use Elcreator\aFina\Checkpoints\CheckpointRepository;
use Elcreator\aFina\Checkpoints\CheckpointScope;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\Timestamp;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * Reads what a service changed and has it compared. It runs when the connector's own schedule calls it, and it only
 * ever calls the reading methods of a ReconciliationSource: nothing is written to a service, whatever it finds.
 *
 * A page whose entities were handled is not listed again; one that a crash interrupted is, and comparing the same
 * reading twice changes nothing. An entity a list does not name is not deleted, it is read by its id once it was
 * not checked for long. One without a local link yet is kept for some days, see UnlinkedEntities.
 */
final class ReconciliationPoller
{
    public const CONSUMER = 'afina.reconciliation';

    /** Readings in a row that failed before a run gives up: the service is down, not the entity. */
    private const MAX_FAILED = 3;

    public function __construct(
        private Reconciliation $reconciliation,
        private ReconciliationQueries $queries,
        private CheckpointRepository $checkpoints,
        private ReconciliationSources $sources,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Lists the changes of one scope from where the last run ended, then reads the entities that are due: those asked
     * for (Reconciliation::requestRecheck()), those whose reading was dropped or failed, and those not checked for long.
     *
     * @param int $maxReads entities read by their id in this run; the others are due in the next one
     * @param int $staleDays after how many days an entity is read although no list named it; 0 never
     * @param (\Closure(): bool)|null $goOn asked before each request, such as for a budget; false ends the run
     * @throws \Throwable what scan() throws; the pages handled before are kept
     */
    public function poll(ScanRequest $scope, int $maxPages = 25, int $maxReads = 50, int $staleDays = 7, ?\Closure $goOn = null): PollResult
    {
        $source = $this->source($scope->provider);
        $result = new PollResult();
        $run = new class ($maxReads) {
            public int $failedInRow = 0;

            public function __construct(public int $readsLeft)
            {
            }
        };
        $go = static function () use ($goOn, $result, $run): bool {
            $result->stopped = match (true) {
                $goOn !== null && !$goOn() => 'cancelled',
                $run->failedInRow >= self::MAX_FAILED => 'failing',
                default => $result->stopped,
            };

            return !in_array($result->stopped, ['cancelled', 'failing'], true);
        };

        $this->list($source, $scope, $maxPages, $result, $run, $go);

        if (!in_array($result->stopped, ['cancelled', 'failing'], true)) {
            // An entity whose link came is due, so it is read below within $maxReads.
            (new UnlinkedEntities())->ask($scope, $source->links(...), fn (EntityIdentity $identity, Subject $local) => $this->later($source, $identity, $local, $result));
        }

        $due = $run->readsLeft > 0 ? $this->due($scope, $staleDays, $run->readsLeft) : [];
        $links = null;

        foreach ($due as $record) {
            if (!$go()) {
                return $result;
            }

            // As in a page: a link that is another one now is reported, not read with the old one.
            $links ??= $source->links(array_map(static fn (ReconciliationRecord $one) => $one->identity, $due));
            $this->read($source, $record->identity, $links[$record->identity->stableId] ?? $record->local, $result, $run);
        }

        return $result;
    }

    /**
     * Reads one entity by its id now and compares it, such as for an operator or after a repair in the service.
     *
     * @param Subject|null $local needed the first time only, when the source does not know the link
     * @throws ReconciliationException UNKNOWN without a source for the provider, or a linked local entity; LINKED when
     *         the record is linked to another one
     */
    public function recheck(EntityIdentity $identity, ?Subject $local = null): ObserveResult
    {
        $source = $this->source($identity->provider);
        $local ??= $source->links([$identity])[$identity->stableId] ?? $this->queries->find($identity)->local
            ?? throw new ReconciliationException(ReconciliationException::UNKNOWN, 'The entity is not linked to a local one.');

        return $this->compare($source, $identity, $local, null, $this->reconciliation->token());
    }

    /** @param \Closure(): bool $go */
    private function list(ReconciliationSource $source, ScanRequest $scope, int $maxPages, PollResult $result, object $run, \Closure $go): void
    {
        $checkpoint = $this->scope($scope);
        $saved = $this->checkpoints->get($checkpoint);
        $revision = $saved->revision ?? 0;
        $cursor = $saved->cursor ?? [];

        while (true) {
            if ($result->pages >= $maxPages) {
                $result->stopped = 'max_pages';

                return;
            }

            if (!$go()) {
                return;
            }

            $token = $this->reconciliation->token();
            $page = $source->scan($scope->from($cursor));

            if (!$this->page($source, $scope, $page, $token, $result, $run, $go)) {
                return; // the cursor stays, so the page is listed again
            }

            $result->pages++;

            if (!$page->complete) {
                $result->stopped = 'incomplete';

                return;
            }

            $stored = $this->checkpoints->locked($checkpoint, static fn (Checkpoint $now) => $now->revision === $revision ? $page->cursor : null);

            if ($stored->revision !== ++$revision) {
                $result->stopped = 'other_run';

                return;
            }

            if (!$page->more) {
                return;
            }

            $cursor = $page->cursor;
        }
    }

    /**
     * @param \Closure(): bool $go
     * @return bool false when the run was cancelled before every entity was handled
     */
    private function page(ReconciliationSource $source, ScanRequest $scope, ScanPage $page, int $token, PollResult $result, object $run, \Closure $go): bool
    {
        $identities = [];

        foreach (array_keys($page->entities) as $stableId) {
            $identities[$stableId] = $scope->identity((string) $stableId);
        }

        $links = $identities === [] ? [] : $source->links(array_values($identities));
        $schema = $source->schema($scope->entityType);
        (new UnlinkedEntities())->wait(array_values(array_diff_key($identities, $links)));

        foreach ($identities as $stableId => $identity) {
            $seen = $page->entities[$stableId];

            if (!isset($links[$stableId])) {
                $result->unlinked++;
                continue;
            }

            if ($seen->revision !== null && $this->reconciliation->touch($identity, $schema, $seen->revision, $links[$stableId], static fn () => $source->readLocal($links[$stableId], $identity), $token)) {
                $result->checked++;
                continue;
            }

            if ($seen->state === Observation::DELETED || $schema->covers($seen)) {
                $this->count($result, $run, $this->guarded($source, $identity, $links[$stableId], fn () => $this->compare($source, $identity, $links[$stableId], $seen, $token)));
            } elseif ($run->readsLeft > 0 && $run->failedInRow < self::MAX_FAILED) {
                if (!$go()) {
                    return false;
                }

                $this->read($source, $identity, $links[$stableId], $result, $run);
            } else {
                // Left for the next run, so that the cursor can go on.
                $this->later($source, $identity, $links[$stableId], $result);
            }
        }

        return true;
    }

    private function later(ReconciliationSource $source, EntityIdentity $identity, Subject $local, PollResult $result): void
    {
        $refused = $this->guarded($source, $identity, $local, fn () => $this->reconciliation->requestRecheck($identity, $local));
        $result->failed += $refused === null ? 0 : 1;
    }

    private function read(ReconciliationSource $source, EntityIdentity $identity, Subject $local, PollResult $result, object $run): void
    {
        $run->readsLeft--;
        $result->reads++;
        $this->count($result, $run, $this->guarded($source, $identity, $local, fn () => $this->compare($source, $identity, $local, null, $this->reconciliation->token())));
    }

    private function count(PollResult $result, object $run, ?ObserveResult $observed): void
    {
        if ($observed === null || $observed->outcome === ObserveResult::UNREADABLE) {
            $result->failed++;
            // A refusal or a bad answer is about the entity, and the next one may well be fine.
            $run->failedInRow = in_array($observed?->record->failure, [null, Unavailable::INVALID_ANSWER, ...Unavailable::LASTING], true) ? 0 : $run->failedInRow + 1;

            return;
        }

        $run->failedInRow = 0;
        $result->checked += in_array($observed->outcome, [ObserveResult::COMPARED, ObserveResult::SAME], true) ? 1 : 0;
        $result->changed += $observed->outcome === ObserveResult::COMPARED ? 1 : 0;
    }

    /** @param Observation|null $external null reads it */
    private function compare(ReconciliationSource $source, EntityIdentity $identity, Subject $local, ?Observation $external, int $token): ObserveResult
    {
        try {
            $external ??= $source->readExternal($identity);
            $localSide = $source->readLocal($local, $identity);
        } catch (\Throwable $e) {
            // Whatever went wrong, it is no statement about the entity.
            $this->logger?->warning('aFina: an entity could not be read for its reconciliation', ['provider' => $identity->provider, 'entity_type' => $identity->entityType, 'error' => $e::class]);
            $external = $localSide = Observation::unavailable(Unavailable::ERROR);
        }

        return $this->reconciliation->observe($identity, $source->schema($identity->entityType), $local, $localSide, $external, $token);
    }

    /**
     * One entity that cannot be recorded must not hold up the others: it is tried again later and later.
     *
     * @param \Closure(): mixed $work
     */
    private function guarded(ReconciliationSource $source, EntityIdentity $identity, Subject $local, \Closure $work): ?ObserveResult
    {
        try {
            $result = $work();

            return $result instanceof ObserveResult ? $result : null;
        } catch (ReconciliationException|\InvalidArgumentException $e) {
            $this->logger?->error('aFina: an entity could not be reconciled', ['provider' => $identity->provider, 'entity_type' => $identity->entityType, 'error' => $e->getMessage()]);
        }

        try {
            $bad = Observation::unavailable(Unavailable::INVALID_ANSWER);
            // A new record needs its link to be tried again; another link is maybe what was refused.
            $link = $this->queries->find($identity)?->local === null ? $local : null;

            return $this->reconciliation->observe($identity, $source->schema($identity->entityType), $link, $bad, $bad, $this->reconciliation->token());
        } catch (ReconciliationException) {
            return null; // erased: there is no record to try again
        }
    }

    /** @return list<ReconciliationRecord> the longest waiting first */
    private function due(ScanRequest $scope, int $staleDays, int $limit): array
    {
        $query = static fn () => DB::table(ReconciliationQueries::RECORDS)->whereNotNull('local_id')->where(['provider' => $scope->provider, 'connection_id' => $scope->connectionId,
            'environment' => $scope->environment, 'organization' => $scope->organization, 'entity_type' => $scope->entityType]);
        $rows = $query()->where('recheck_at', '<=', Timestamp::format(Carbon::now()))->orderBy('recheck_at')->orderBy('id')->limit($limit)->get()->all();

        if ($staleDays > 0 && count($rows) < $limit) {
            $rows = [...$rows, ...$query()->whereNull('recheck_at')->where('checked_at', '<', Timestamp::format(Carbon::now()->subDays($staleDays)))
                ->orderBy('checked_at')->orderBy('id')->limit($limit - count($rows))->get()->all()];
        }

        return array_map($this->queries->hydrate(...), array_values($rows));
    }

    private function scope(ScanRequest $scope): CheckpointScope
    {
        return new CheckpointScope(self::CONSUMER . '.' . $scope->provider, $scope->entityType, $scope->connectionId, hash('sha256', $scope->organization), $scope->environment);
    }

    private function source(string $provider): ReconciliationSource
    {
        return $this->sources->get($provider) ?? throw new ReconciliationException(ReconciliationException::UNKNOWN, "No package compares the entities of {$provider}.");
    }
}
