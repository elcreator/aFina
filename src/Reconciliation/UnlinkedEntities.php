<?php

namespace Elcreator\aFina\Reconciliation;

use Carbon\Carbon;
use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Privacy\Erasures;
use Illuminate\Support\Facades\DB;

/**
 * Entities a list named before they had a local link. The cursor goes on, so nothing would name them again when the
 * link comes: the source is asked for it a while longer, and nobody else is. Most are the accountant's own and never
 * get one, so they are asked for less and less, and forgotten.
 *
 * @internal for ReconciliationPoller
 */
final class UnlinkedEntities
{
    public const TABLE = 'afina_reconciliation_unlinked';

    /** Days after the last listing a link is waited for. */
    public const DAYS = 7;

    /** Days after which a row goes unasked, such as of a scope that is polled no more. */
    private const FORGOTTEN_DAYS = 30;

    private const FIRST_SECONDS = 300;
    private const BATCH = 200;
    /** Batches of one run. */
    private const BATCHES = 10;

    /** @param list<EntityIdentity> $identities just listed, without a link */
    public function wait(array $identities): void
    {
        $now = Carbon::now();

        foreach (array_chunk($identities, self::BATCH) as $chunk) {
            $erasures = new Erasures();

            if ($erasures->isEntityErased(...$chunk)) {
                $chunk = array_filter($chunk, static fn (EntityIdentity $one) => !$erasures->isEntityErased($one));
            }

            DB::table(self::TABLE)->upsert(array_map(static fn (EntityIdentity $one) => $one->toArray() + ['identity_hash' => $one->hash(),
                'seen_at' => Timestamp::format($now), 'ask_at' => Timestamp::format($now->copy()->addSeconds(self::FIRST_SECONDS))], array_values($chunk)), ['identity_hash'], ['seen_at', 'ask_at']);
        }
    }

    /**
     * Asks for the links that are due, the longest waiting first. An entity is forgotten only after $linked had it.
     *
     * @param \Closure(list<EntityIdentity>): array<array-key, Subject> $links
     * @param \Closure(EntityIdentity, Subject): void $linked
     */
    public function ask(ScanRequest $scope, \Closure $links, \Closure $linked): void
    {
        for ($batch = 0; $batch < self::BATCHES; $batch++) {
            $now = Carbon::now();
            $rows = DB::table(self::TABLE)->where(['provider' => $scope->provider, 'connection_id' => $scope->connectionId, 'environment' => $scope->environment,
                'organization' => $scope->organization, 'entity_type' => $scope->entityType])->where('ask_at', '<=', Timestamp::format($now))
                ->orderBy('ask_at')->orderBy('id')->limit(self::BATCH)->get()->all();

            if ($rows === []) {
                break;
            }

            $identities = array_map(static fn (object $row) => $scope->identity((string) $row->stable_id), array_values($rows));
            $found = $links($identities);
            $done = $left = [];

            foreach (array_values($rows) as $i => $row) {
                if (isset($found[$row->stable_id])) {
                    $linked($identities[$i], $found[$row->stable_id]);
                    $done[$row->seen_at][] = $row->id;
                } else {
                    $left[$row->seen_at][] = $row->id;
                }
            }

            foreach ($done as $seen => $ids) {
                $this->rows($ids, $seen)->delete();
            }

            foreach ($left as $seen => $ids) {
                $until = Carbon::parse($seen)->addDays(self::DAYS);

                if ($until <= $now) {
                    $this->rows($ids, $seen)->delete();
                    continue;
                }

                // Again after as long as it waited so far, and a last time when the days are over.
                $next = $now->copy()->addSeconds((int) max(self::FIRST_SECONDS, Carbon::parse($seen)->diffInSeconds($now)));
                $this->rows($ids, $seen)->update(['ask_at' => Timestamp::format($next < $until ? $next : $until)]);
            }
        }

        DB::table(self::TABLE)->where('seen_at', '<', Timestamp::format(Carbon::now()->subDays(self::FORGOTTEN_DAYS)))->delete();
    }

    /** @param list<int|string> $ids rows as they were read: one listed again meanwhile waits anew */
    private function rows(array $ids, string $seen): \Illuminate\Database\Query\Builder
    {
        return DB::table(self::TABLE)->whereIn('id', $ids)->where('seen_at', $seen);
    }
}
