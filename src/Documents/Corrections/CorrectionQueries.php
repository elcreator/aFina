<?php

namespace Elcreator\aFina\Documents\Corrections;

use Carbon\Carbon;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\ObservationStore;
use Elcreator\aFina\Documents\RecordedObservation;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\External\MirroredRefunds;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;

/**
 * Reads the corrections of issued documents and where each document stands after them. What is left to correct counts
 * reserved and issued corrections (never abandoned or withdrawn ones), and correcting documents recorded without one (an older package's credit note
 * linked by `corrects`), from their own totals. What cannot be told stays unknown.
 */
final class CorrectionQueries
{
    private const RELATIONS = [Correction::CORRECTS, Correction::CANCELS, Correction::REPLACES];

    private const MOVES = 'afina_document_correction_moves';
    private const DECISIONS = 'afina_document_correction_decisions';

    public function __construct(private ?string $connection = null)
    {
    }

    /** Where the document stands after its corrections; null when no such document is recorded. */
    public function position(string $originalId): ?CorrectionPosition
    {
        $db = $this->db();
        $original = $db->table('afina_documents')->where('uuid', $originalId)->first();

        return $original === null ? null : $this->positionOf($db, $original);
    }

    /**
     * Whether the ledger's tables exist, so a package can tell an aFina whose migrations have not run yet. Never throws:
     * a database it cannot ask is not installed either.
     */
    public function installed(): bool
    {
        try {
            $schema = $this->db()->getSchemaBuilder();

            return $schema->hasTable('afina_document_corrections') && $schema->hasTable('afina_document_correction_lines')
                && $schema->hasTable('afina_document_correction_settlements');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether settlements of withdrawn corrections can be moved and released, and settlements outside aFina identified.
     *
     * @internal for the ledger
     */
    public function tracesMoves(DbConnection $db): bool
    {
        return $db->getSchemaBuilder()->hasTable(self::MOVES);
    }

    /**
     * Whether a release tells how much of it was handed over to external settlement.
     *
     * @internal for CorrectionDecisions
     */
    public function tracesHandOvers(DbConnection $db): bool
    {
        return $db->getSchemaBuilder()->hasColumn(self::DECISIONS, 'handed_over_minor');
    }

    public function find(string $correctionId): ?CorrectionRecord
    {
        $db = $this->db();
        $row = $db->table('afina_document_corrections')->where('uuid', $correctionId)->first();

        return $row === null ? null : $this->records($db, [$row])[0];
    }

    /**
     * The correction a correcting document stands for, found by the document's aFina id, whatever its status; null when
     * none is recorded. A credit note of several invoices stands for one correction of each: name the original, or it is
     * `document_ambiguous`. A cancellation in place is found by the cancelled original's own id.
     *
     * @throws CorrectionException document_ambiguous
     */
    public function forDocument(string $documentId, ?string $originalId = null): ?CorrectionRecord
    {
        $db = $this->db();
        $ids = $db->table('afina_documents')->whereIn('uuid', array_filter([$documentId, $originalId], static fn (?string $id) => $id !== null))->pluck('id', 'uuid')->all();

        if (!isset($ids[$documentId]) || ($originalId !== null && !isset($ids[$originalId]))) {
            return null;
        }

        $rows = $db->table('afina_document_corrections')->where('document_id', $ids[$documentId])
            ->when($originalId !== null, static fn ($q) => $q->where('original_id', $ids[$originalId]))->orderBy('id')->limit(2)->get()->all();

        if (count($rows) > 1) {
            throw new CorrectionException('document_ambiguous', "Document {$documentId} stands for corrections of several originals: name the original.");
        }

        return $rows === [] ? null : $this->records($db, $rows)[0];
    }

    /** @internal for the ledger, under the original's lock */
    public function positionOf(DbConnection $db, object $original): CorrectionPosition
    {
        $rows = $db->table('afina_document_corrections')->where('original_id', $original->id)->orderBy('id')->get()->all();
        $records = $this->records($db, $rows);
        $state = $this->state($db, $original, $records);
        $currency = $original->currency === null ? null : (string) $original->currency;
        $duties = [];

        $cancelled = $db->table('afina_documents')->whereIn('uuid', array_filter(array_map(static fn (CorrectionRecord $r) => $r->documentId, $records)))
            ->where('lifecycle', DocumentStatus::CANCELLED)->pluck('uuid')->all();

        $undecided = $this->undecided($db, $records);

        foreach ($records as $r) {
            // A cancellation in place names the cancelled original itself: that is what it records, nothing to review.
            if ($r->status === CorrectionRecord::ISSUED && !$r->inPlace() && in_array($r->documentId, $cancelled, true)) {
                // Still counted: whether the cancelled correction is in force again is for a person to tell.
                $duties[] = new CorrectionDuty(CorrectionDuty::REVIEW, abs($r->netMinor), $r->currency, $r->id, $r->documentId, code: 'correcting_document_cancelled');
            }

            $held = array_sum(array_map(static fn (SettlementRecord $s) => $undecided[$s->id] ?? 0, $r->settlements));

            if ($held > 0) {
                // Its settlements are kept: where that money belongs now is for a person to tell.
                $duties[] = new CorrectionDuty(CorrectionDuty::REVIEW, $held, $r->currency, $r->id, $r->documentId, code: 'withdrawn_settled');
            }

            if ($r->status === CorrectionRecord::PENDING) {
                $duties[] = new CorrectionDuty(CorrectionDuty::ISSUE, abs($r->netMinor), $r->currency, $r->id, $r->documentId, code: $r->blockedCode);
            } elseif ($r->outstandingMinor() > 0) {
                $duties[] = new CorrectionDuty($r->netMinor < 0 ? CorrectionDuty::SETTLE : CorrectionDuty::PAY, $r->outstandingMinor(), $r->currency, $r->id, $r->documentId);
            }
        }

        foreach ($state['unrecorded'] as [$documentId, $net]) {
            $duties[] = new CorrectionDuty(CorrectionDuty::RECORD, $net === null ? null : abs($net), $currency, documentId: $documentId);
        }

        foreach ($state['unknown'] as $documentId) {
            $duties[] = new CorrectionDuty(CorrectionDuty::REVIEW, null, $currency, documentId: $documentId, code: 'effect_unknown');
        }

        foreach ($state['differing'] as [$documentId, $correctionId]) {
            $duties[] = new CorrectionDuty(CorrectionDuty::REVIEW, null, $currency, $correctionId, $documentId, code: 'expected_document_differs');
        }

        foreach ($state['followers'] as $externalId) {
            $duties[] = new CorrectionDuty(CorrectionDuty::REVIEW, null, $currency, code: 'followed_unrecorded', externalId: $externalId);
        }

        if (self::below($state)) {
            $duties[] = new CorrectionDuty(CorrectionDuty::REVIEW, $state['total'] === null ? null : max(0, -$state['total']), $currency, code: 'over_corrected');
        }

        $applied = array_filter($records, static fn (CorrectionRecord $r) => $r->status !== CorrectionRecord::WITHDRAWN && self::appliedMinor($r) > 0);
        $open = $applied === [] ? null : $this->openMinor($db, $original, $records);

        if ($open !== null && $open < 0) {
            // A payment recorded after a credit was applied: nothing is reversed, a person decides.
            $duties[] = new CorrectionDuty(CorrectionDuty::REVIEW, -$open, $currency, end($applied)->id, end($applied)->documentId, code: 'applied_then_paid');
        }

        $mirrored = [];

        foreach ($this->unallocatedRefunds($db, $original) as $refund) {
            if ($refund['mirrored'] !== null) {
                $mirrored[] = $refund['mirrored'];
                continue;
            }

            $duties[] = new CorrectionDuty($refund['overlap'] ? CorrectionDuty::REVIEW : CorrectionDuty::CORRECT, $refund['open'], $refund['currency'], refundId: $refund['uuid'],
                code: $refund['overlap'] ? 'refund_overlap_unknown' : null);
        }

        return new CorrectionPosition((string) $original->uuid, $currency, $state['original'], $state['total'], $state['buckets'], $state['lines'], $state['closed'],
            $records, array_column($state['unrecorded'], 0), $duties, $mirrored);
    }

    /**
     * What withdrawn corrections hold of their settlements that nothing tells about yet, by settlement id: not the parts
     * another correction took over or a person released, nor what is of a refund the corrections that stand use up.
     * A refund that failed is used by none: money outside aFina that was identified as it still went back.
     *
     * @internal for CorrectionDecisions
     * @param list<CorrectionRecord> $records
     * @return array<string, int>
     */
    public function undecided(DbConnection $db, array $records): array
    {
        $held = [];
        $named = [];
        $parts = [];

        foreach ($records as $r) {
            foreach ($r->status === CorrectionRecord::WITHDRAWN ? $r->settlements : [] as $s) {
                if ($s->heldMinor() > 0) {
                    $held[$s->id] = $s->heldMinor();
                    $named += $s->refundId() === null ? [] : [$s->id => $s->refundId()];
                    $parts[$s->id] = $s->heldRefundMinor();
                }
            }
        }

        $refunds = array_values(array_unique($named));
        $amounts = $refunds === [] || !$db->getSchemaBuilder()->hasTable('afina_refunds') ? []
            : $db->table('afina_refunds')->whereIn('uuid', $refunds)->where('status', '!=', 'failed')->pluck('amount_minor', 'uuid')->all();
        $used = $this->standing($amounts === [] ? [] : $this->refundSettlements($db, $refunds));

        foreach ($named as $id => $refund) {
            $held[$id] -= isset($amounts[$refund]) && ($used[$refund] ?? 0) >= (int) $amounts[$refund] ? $parts[$id] : 0;
        }

        return array_filter($held);
    }

    /**
     * What is left to correct, with a candidate correction counted when given.
     *
     * @internal for the ledger
     * @param list<CorrectionRecord> $records
     * @param array{0: list<CorrectionLine>, 1: ?int, 2: bool}|null $candidate lines, net and whether it cancels or replaces
     * @param Correction|null $for the correction being recorded: its own document is not counted apart from it
     * @return array{original: ?int, total: ?int, buckets: ?array, lines: array, closed: bool, unknown: list<string>, differing: list<array{0: string, 1: string}>, unrecorded: list<array{0: string, 1: ?int}>, followers: list<string>, originals: array<string, array{0: int, 1: int}>}
     */
    public function state(DbConnection $db, object $original, array $records, ?array $candidate = null, ?Correction $for = null): array
    {
        [$total, $buckets] = self::originalAmounts($original);

        $state = ['original' => $total, 'total' => $total, 'buckets' => $buckets, 'lines' => [], 'closed' => false, 'unknown' => [], 'differing' => [], 'unrecorded' => [],
            'followers' => [], 'originals' => []];
        $counted = array_values(array_filter($records, static fn (CorrectionRecord $r) => !in_array($r->status, [CorrectionRecord::ABANDONED, CorrectionRecord::WITHDRAWN], true)));
        $effects = array_map(static fn (CorrectionRecord $r) => [$r->lines, $r->netMinor, $r->relation !== Correction::CORRECTS], $counted);

        if ($candidate !== null) {
            $effects[] = $candidate;
        }

        // A line is checked from the first time its original amounts were told, also by a correction withdrawn since:
        // the amounts describe the original, whether or not that correction still counts.
        $told = array_map(static fn (CorrectionRecord $r) => $r->lines, array_filter($records, static fn (CorrectionRecord $r) => $r->status !== CorrectionRecord::ABANDONED));

        if ($candidate !== null) {
            $told[] = $candidate[0];
        }

        foreach (array_merge([], ...$told) as $line) {
            if ($line->lineKey !== null && $line->originalBaseMinor !== null) {
                $state['originals'][$line->lineKey . '|' . $line->treatment()] ??= [$line->originalBaseMinor, $line->originalVatMinor];
                $state['lines'][$line->lineKey . '|' . $line->treatment()] ??= ['line_key' => $line->lineKey, 'rate' => $line->rate, 'category' => $line->category,
                    'base_minor' => $line->originalBaseMinor, 'vat_minor' => $line->originalVatMinor];
            }
        }

        foreach ($this->unrecordedDocuments($db, $original, $counted, $for) as [$documentId, $effect, $differsFrom]) {
            if ($differsFrom !== null) {
                // The reservation is counted, but the issued document under its expected id is not what it reserved.
                $state['differing'][] = [$documentId, $differsFrom];
                continue;
            }

            if ($effect === null) {
                $state['unknown'][] = $documentId;
                $state['total'] = null;
                $state['buckets'] = null;
                continue;
            }

            $state['unrecorded'][] = [$documentId, $effect[1]];
            $effects[] = $effect;
        }

        foreach ($effects as [$lines, $net, $closes]) {
            self::apply($state, $lines, $net, $closes);
        }

        // A document the service shows as following the original, that aFina holds neither as a document nor as a correction.
        $state['followers'] = $this->unrecordedFollowers($db, $original, $counted, $for);

        // Applied in any order, an effect that cannot be told stays unknown: a cancellation or replacement does not settle it.
        if ($state['unknown'] !== [] || $state['differing'] !== [] || $state['followers'] !== []) {
            $state['total'] = null;
            $state['buckets'] = null;
        }

        return $state;
    }

    /** @return array{0: ?int, 1: ?array} the original's total (tax base and VAT) and its buckets per tax treatment */
    private static function originalAmounts(object $original): array
    {
        $totals = $original->totals === null ? null : json_decode((string) $original->totals, true);

        if (!is_array($totals)) {
            return [null, null];
        }

        $breakdown = $totals['vat_breakdown'] ?? [];
        $buckets = $breakdown === [] ? null : self::buckets($breakdown, 1);

        return [$buckets !== null ? array_sum(array_map(static fn (array $b) => $b['base_minor'] + $b['vat_minor'], $buckets)) : self::amountOf($totals), $buckets];
    }

    /**
     * What the original still has open for credits applied to it: its total, less what was paid for it or its orders
     * net of refunds, less refunds that settled its corrections (that money is no longer paid for it, yet its credit
     * lowered the total), less credits kept for the customer or offset against another document, less credits applied
     * to it before. Below zero when it was paid after a credit was applied.
     * Null when that cannot be told: no total or currency, a related payment in another currency or of unknown status,
     * or an external refund told while the payments show refunds beyond those settled through aFina.
     * A withdrawn correction's settlements no longer count: its credit is gone, `withdrawn_settled` asks a person about them.
     * An external refund identified as an aFina refund counts as that refund, once it is confirmed.
     *
     * @internal for the ledger
     * @param list<CorrectionRecord>|null $records the original's corrections, read when not given
     */
    public function openMinor(DbConnection $db, object $original, ?array $records = null): ?int
    {
        $total = self::originalAmounts($original)[0];

        if ($total === null || $original->currency === null) {
            return null;
        }

        $records ??= $this->records($db, $db->table('afina_document_corrections')->where('original_id', $original->id)->orderBy('id')->get()->all());
        $ids = $this->relatedPayments($db, $original);
        $payments = $ids === [] ? [] : $db->table('afina_payments')->whereIn('id', $ids)->get(['status', 'currency', 'captured_minor', 'refunded_minor'])->all();
        $open = $total;
        $refundedInTotals = 0;

        foreach ($payments as $p) {
            if ($p->status === 'unknown' || $p->currency !== $original->currency) {
                return null;
            }

            $open -= (int) $p->captured_minor - (int) $p->refunded_minor;
            $refundedInTotals += (int) $p->refunded_minor;
        }

        $viaAfina = [];
        $external = 0;
        $identified = array_filter(array_merge([], ...array_map(static fn (CorrectionRecord $r) => array_column($r->settlements, 'identifiedAs'), $records)));
        $identified = $identified === [] ? [] : $db->table('afina_refunds')->whereIn('uuid', $identified)->pluck('status', 'uuid')->all();
        $confirmed = static fn (SettlementRecord $s): bool => $s->kind === Settlement::REFUND ? $s->status === SettlementRecord::SETTLED
            : ($identified[(string) $s->identifiedAs] ?? null) === 'confirmed';
        // The money went back outside aFina: were the refund it was taken for to fail, it is an external refund again.
        $unidentified = static fn (SettlementRecord $s): int => $s->kind !== Settlement::EXTERNAL_REFUND ? 0
            : $s->amountMinor - (($identified[(string) $s->identifiedAs] ?? 'failed') === 'failed' ? 0 : $s->identifiedMinor);

        foreach ($records as $r) {
            foreach ($r->settlements as $s) {
                // Money refunded for a withdrawn correction is in the payment totals too, also a part moved or released since as
                // that refund; not one moved as other money while the refund was failed.
                if ($confirmed($s)) {
                    self::hold($viaAfina[(string) $s->refundId()], $r->status === CorrectionRecord::WITHDRAWN, $r->id, $s->heldRefundMinor() + $s->freedRefundMinor);
                }

                $external += $r->status !== CorrectionRecord::WITHDRAWN ? $unidentified($s) : 0;
            }

            foreach ($r->status === CorrectionRecord::WITHDRAWN ? [] : $r->settlements as $s) {
                // A credit kept or offset elsewhere lowered the total with no money returned; a debit's offset lowers nothing here.
                $noMoney = $r->direction === CorrectionRecord::CREDIT && in_array($s->kind, [Settlement::OFFSET, Settlement::RETAINED], true);
                $open -= $noMoney || $s->kind === Settlement::APPLIED ? $s->amountMinor : ($confirmed($s) ? $s->refundMinor() : 0);
            }
        }

        // An external refund carries no id of a payment refund, so a refund the totals show beyond those settled through aFina
        // may be it or another one: the open amount is then not known, rather than guessed from the totals.
        return $external > 0 && $refundedInTotals > $this->refundedOnce($db, $viaAfina) ? null : $open;
    }

    /**
     * What the refunds settled, each counted at most at its own amount: a withdrawn correction and its replacement may
     * both name the same part of a refund, so the two are not added (the larger counts, which leaves more of the
     * overlap unknown rather than guessed). Withdrawn corrections of a chain of replacements are not added either.
     *
     * @param array<string, array{standing?: int, withdrawn?: array<int|string, int>}> $byRefund amount settled per refund uuid
     */
    private function refundedOnce(DbConnection $db, array $byRefund): int
    {
        $amounts = $byRefund === [] ? [] : $db->table('afina_refunds')->whereIn('uuid', array_keys($byRefund))->pluck('amount_minor', 'uuid')->all();

        return array_sum(array_map(static fn (string $uuid, array $parts) => min(self::heldOnce($parts), (int) ($amounts[$uuid] ?? PHP_INT_MAX)), array_keys($byRefund), $byRefund));
    }

    /**
     * Adds what a correction settled of a refund: standing ones add up, withdrawn ones are kept apart per correction.
     *
     * @param array{standing?: int, withdrawn?: array<int|string, int>, moved?: array<int|string, int>}|null $parts
     * @param int $moved what corrections that stand took over from this withdrawn one: known to be another part than the amount
     */
    private static function hold(?array &$parts, bool $withdrawn, int|string $correction, int $amount, int $moved = 0): void
    {
        if ($withdrawn) {
            $parts['withdrawn'][$correction] = ($parts['withdrawn'][$correction] ?? 0) + $amount;
            $parts['moved'][$correction] = ($parts['moved'][$correction] ?? 0) + $moved;
        } else {
            $parts['standing'] = ($parts['standing'] ?? 0) + $amount;
        }
    }

    /**
     * What a refund is held for at least: the standing allocations, or the largest one a single withdrawn correction
     * held when that is more, together with what others took over from it. Successive replacements may each name the same
     * part, so withdrawn ones are not summed here.
     *
     * @param array{standing?: int, withdrawn?: array<int|string, int>, moved?: array<int|string, int>} $parts
     */
    private static function heldOnce(array $parts): int
    {
        $withdrawn = $parts['withdrawn'] ?? [];

        return max([$parts['standing'] ?? 0, ...array_map(static fn (int|string $c) => $withdrawn[$c] + ($parts['moved'][$c] ?? 0), array_keys($withdrawn))]);
    }

    /**
     * What a refund is held for at most: every allocation as a separate part. It differs from heldOnce() when more than
     * one correction named the refund, and then aFina cannot tell a replacement of the same part from another part.
     *
     * @param array{standing?: int, withdrawn?: array<int|string, int>} $parts
     */
    private static function heldAtMost(array $parts): int
    {
        return ($parts['standing'] ?? 0) + array_sum($parts['withdrawn'] ?? []);
    }

    private static function appliedMinor(CorrectionRecord $r): int
    {
        return array_sum(array_map(static fn (SettlementRecord $s) => $s->kind === Settlement::APPLIED ? $s->amountMinor : 0, $r->settlements));
    }

    /** Whether a known remaining amount is below zero. */
    public static function below(array $state): bool
    {
        $negative = static fn (array $b) => $b['base_minor'] < 0 || $b['vat_minor'] < 0;

        return ($state['total'] !== null && $state['total'] < 0) || array_filter($state['buckets'] ?? [], $negative) !== []
            || array_filter($state['lines'], $negative) !== [];
    }

    /**
     * @param list<CorrectionLine> $lines
     */
    private static function apply(array &$state, array $lines, ?int $net, bool $closes): void
    {
        if ($lines === [] && $net !== 0 && !$closes) {
            // Only a total: what it did per tax treatment is not known.
            $state['buckets'] = null;
        }

        foreach ($lines as $line) {
            $key = $line->treatment();

            if ($state['buckets'] !== null) {
                $state['buckets'][$key] ??= ['rate' => $line->rate, 'category' => $line->category, 'base_minor' => 0, 'vat_minor' => 0];
                $state['buckets'][$key]['base_minor'] += $line->baseDeltaMinor;
                $state['buckets'][$key]['vat_minor'] += $line->vatDeltaMinor;
            }

            if ($line->lineKey !== null && isset($state['lines'][$line->lineKey . '|' . $key])) {
                $state['lines'][$line->lineKey . '|' . $key]['base_minor'] += $line->baseDeltaMinor;
                $state['lines'][$line->lineKey . '|' . $key]['vat_minor'] += $line->vatDeltaMinor;
            }
        }

        $state['total'] = $state['total'] === null || $net === null ? null : $state['total'] + $net;

        if ($closes) {
            // Cancelled or replaced: nothing is left, whatever was known.
            $state['closed'] = true;
            $state['total'] = 0;
            $state['buckets'] = array_map(static fn (array $b) => ['base_minor' => 0, 'vat_minor' => 0] + $b, $state['buckets'] ?? []);
            $state['lines'] = array_map(static fn (array $b) => ['base_minor' => 0, 'vat_minor' => 0] + $b, $state['lines']);
        }
    }

    /**
     * Issued documents that correct, cancel or replace the original and have no correction here, with what they did:
     * [lines, net, closes], or null when that cannot be told; and the correction without a document whose document it
     * would be by its external id, when it is not what that correction stands for.
     *
     * @param list<CorrectionRecord> $records
     * @return list<array{0: string, 1: ?array, 2: ?string}>
     */
    private function unrecordedDocuments(DbConnection $db, object $original, array $records, ?Correction $for = null): array
    {
        $rows = $db->table('afina_document_links as l')->join('afina_documents as d', 'd.id', '=', 'l.document_id')
            ->where('l.type', DocumentLink::DOCUMENT)->whereIn('l.relation', self::RELATIONS)->where('l.target_id', $original->uuid)
            ->where('d.lifecycle', DocumentStatus::ISSUED)->orderBy('d.id')
            ->get(['d.uuid', 'd.provider', 'd.external_id', 'd.kind', 'd.currency', 'd.totals', 'l.relation'])->all();
        $held = array_filter([...array_map(static fn (CorrectionRecord $r) => $r->documentId, $records), $for?->documentId]);
        $keys = [...array_map(static fn (CorrectionRecord $r) => $r->source . "\n" . $r->key, $records), ...($for === null ? [] : [$for->source . "\n" . $for->key]),
            ...self::expected($records, $for, true)];
        // The document record() would attach to each correction without one (CorrectionLedger::correctingDocument()).
        $claims = [];

        foreach ($records as $r) {
            if ($r->documentId === null) {
                $claims[$r->source . "\n" . ($r->documentExternalId ?? $r->key)] = $r;
            }
        }

        $found = [];

        foreach ($rows as $row) {
            if (isset($found[$row->uuid]) || in_array($row->uuid, $held, true)) {
                continue;
            }

            $claim = $claims[$row->provider . "\n" . $row->external_id] ?? null;
            $effect = $this->effectOf($db, $row, $original);

            if ($claim !== null && ($row->relation !== $claim->relation
                    || ($row->relation === Correction::CORRECTS && !self::matches($effect, $claim->lines, $claim->netMinor)))) {
                $found[$row->uuid] = [(string) $row->uuid, $effect, $claim->id];
            } elseif (!in_array($row->provider . "\n" . $row->external_id, $keys, true)) {
                $found[$row->uuid] = [(string) $row->uuid, $effect, null];
            }
        }

        return array_values($found);
    }

    /**
     * The external ids correcting documents will have, of corrections with no document yet (Correction::$documentExternalId).
     *
     * @param list<CorrectionRecord> $records
     * @return list<string> each as `source\nid`, or the id alone
     */
    private static function expected(array $records, ?Correction $for, bool $withSource): array
    {
        $ids = [];

        foreach ([...$records, ...($for === null ? [] : [$for])] as $c) {
            if ($c->documentId === null && $c->documentExternalId !== null) {
                $ids[] = ($withSource ? $c->source . "\n" : '') . $c->documentExternalId;
            }
        }

        return $ids;
    }

    /**
     * External ids of documents seen following the original in its service (DocumentRegistry::observe()) that are neither
     * recorded as linked to it nor reported as a correction under that key.
     *
     * @param list<CorrectionRecord> $records
     * @return list<string>
     */
    private function unrecordedFollowers(DbConnection $db, object $original, array $records, ?Correction $for): array
    {
        if (!$db->getSchemaBuilder()->hasTable('afina_document_observations')) {
            return [];
        }

        $followers = array_filter(ObservationStore::forDocuments($db, [(int) $original->id])[(int) $original->id] ?? [],
            static fn (RecordedObservation $o) => $o->kind === RecordedObservation::FOLLOWED);
        $keys = [...array_map(static fn (CorrectionRecord $r) => $r->key, $records), ...($for === null ? [] : [$for->key]), ...self::expected($records, $for, false)];
        $linked = $db->table('afina_document_links as l')->join('afina_documents as d', 'd.id', '=', 'l.document_id')
            ->where('l.type', DocumentLink::DOCUMENT)->where('l.target_id', $original->uuid)->get(['d.uuid', 'd.external_id'])->all();
        $open = [];

        foreach ($followers as $o) {
            $externalId = (string) $o->data['external_id'];

            if (!in_array($externalId, $keys, true) && !in_array($externalId, array_column($linked, 'external_id'), true)
                && !in_array($o->data['document_id'] ?? null, array_column($linked, 'uuid'), true)) {
                $open[$externalId] = $externalId;
            }
        }

        return array_values($open);
    }

    /**
     * What a correcting document did, from its own totals: [lines, net, closes], or null when that cannot be told.
     *
     * @internal for the ledger
     */
    public function effectOf(DbConnection $db, object $doc, object $original): ?array
    {
        if ($doc->relation !== Correction::CORRECTS) {
            return [[], null, true];
        }

        // A credit note of several documents does not tell how much it took from each.
        $targets = $db->table('afina_document_links as l')->join('afina_documents as d', 'd.id', '=', 'l.document_id')->where('d.uuid', $doc->uuid)
            ->where('l.type', DocumentLink::DOCUMENT)->where('l.relation', Correction::CORRECTS)->distinct()->count('l.target_id');

        if ($targets > 1) {
            return null;
        }

        $totals = $doc->totals === null ? null : json_decode((string) $doc->totals, true);

        if ($doc->kind !== LegalDocument::CREDIT_NOTE || !is_array($totals) || $doc->currency !== $original->currency) {
            return null;
        }

        $breakdown = $totals['vat_breakdown'] ?? [];

        if ($breakdown !== []) {
            $lines = array_map(static fn (array $b) => new CorrectionLine($b['rate'], -$b['base_minor'], -$b['vat_minor'], $b['category']), self::buckets($breakdown, 1));

            return [array_values($lines), -array_sum(array_map(static fn (array $b) => $b['base_minor'] + $b['vat_minor'], $breakdown)), false];
        }

        return [[], -self::amountOf($totals), false];
    }

    /**
     * Whether lines and a net amount are what a correcting document's effect says it changed; true when that cannot be told.
     *
     * @internal for the ledger
     * @param list<CorrectionLine> $lines
     */
    public static function matches(?array $effect, array $lines, int $net): bool
    {
        if ($effect === null) {
            return true;
        }

        $sum = static function (array $lines): array {
            $sums = [];

            foreach ($lines as $l) {
                $sums[$l->treatment()] = [($sums[$l->treatment()][0] ?? 0) + $l->baseDeltaMinor, ($sums[$l->treatment()][1] ?? 0) + $l->vatDeltaMinor];
            }

            ksort($sums);

            return array_filter($sums, static fn (array $s) => $s !== [0, 0]);
        };

        return $effect[0] !== [] ? $sum($effect[0]) === $sum($lines) : $effect[1] === $net;
    }

    /** Tax base and VAT together, else the gross, else the amount payable: one measure for originals and credit notes. */
    private static function amountOf(array $totals): int
    {
        return match (true) {
            isset($totals['tax_base'], $totals['vat']) => $totals['tax_base']['amount_minor'] + $totals['vat']['amount_minor'],
            isset($totals['gross']) => $totals['gross']['amount_minor'],
            default => $totals['total']['amount_minor'],
        };
    }

    /** @return array<string, array{rate: string, category: ?string, base_minor: int, vat_minor: int}> */
    private static function buckets(array $breakdown, int $sign): array
    {
        $buckets = [];

        foreach ($breakdown as $b) {
            $key = CorrectionLine::treatmentOf($b['rate'], $b['category'] ?? null);
            $buckets[$key] ??= ['rate' => $b['rate'], 'category' => $b['category'] ?? null, 'base_minor' => 0, 'vat_minor' => 0];
            $buckets[$key]['base_minor'] += $sign * $b['base_minor'];
            $buckets[$key]['vat_minor'] += $sign * $b['vat_minor'];
        }

        return $buckets;
    }

    /**
     * Confirmed refunds of the original's payments (linked to it, or of its orders) that no correction accounts for.
     *
     * Several corrections naming a refund may name one part or separate parts: the amount open is then not known (null).
     * `overlap` tells that the refund may be fully held (a review), otherwise some of it is open for sure (a correction).
     * `mirrored` is the note of one that only follows money the accounting service took away: nothing is due for it.
     *
     * @return list<array{uuid: string, open: ?int, currency: string, overlap: bool, mirrored: ?MirroredRefund}>
     */
    private function unallocatedRefunds(DbConnection $db, object $original): array
    {
        if (!$db->getSchemaBuilder()->hasTable('afina_refunds')) {
            return [];
        }

        $refunds = $db->table('afina_refunds')->whereIn('payment_id', $this->relatedPayments($db, $original))->where('status', 'confirmed')->orderBy('id')
            ->get(['uuid', 'amount_minor', 'currency', ...self::createdColumns($db)])->all();
        $parts = [];
        $mirrors = (new MirroredRefunds())->of($db, array_map(static fn (object $r) => (string) $r->uuid, $refunds));

        foreach ($refunds === [] ? [] : $this->refundSettlements($db, array_column($refunds, 'uuid')) as $s) {
            self::hold($parts[$s['refund']], $s['withdrawn'], $s['correction'], $s['amount'] - $s['freed'], $s['moved']);
        }

        $open = [];

        foreach ($refunds as $r) {
            $held = $parts[$r->uuid] ?? [];
            $left = (int) $r->amount_minor - self::heldOnce($held);
            $overlap = self::heldAtMost($held) !== self::heldOnce($held);

            if ($left > 0) {
                $mirror = $mirrors[(string) $r->uuid] ?? null;
                $open[] = ['uuid' => (string) $r->uuid, 'open' => $overlap ? null : $left, 'currency' => (string) $r->currency,
                    'overlap' => $overlap && (int) $r->amount_minor <= self::heldAtMost($held),
                    'mirrored' => $mirror === null ? null : new MirroredRefund((string) $r->uuid, $overlap ? null : $left, (string) $r->currency, $mirror['service'],
                        self::createdAt($r), $mirror['linked_ts'] === null ? null : Timestamp::format(new \DateTimeImmutable('@' . $mirror['linked_ts'])))];
            }
        }

        return $open;
    }

    /** @return list<string> the columns of a refund createdAt() reads */
    private static function createdColumns(DbConnection $db): array
    {
        return ['created_at', ...($db->getSchemaBuilder()->hasColumns('afina_refunds', ['created_ts', 'day_zone']) ? ['created_ts', 'day_zone'] : [])];
    }

    private static function createdAt(object $refund): ?string
    {
        return ($created = EventTime::told($refund, 'created_at')) === null ? null : Timestamp::format($created);
    }

    /**
     * Confirmed refunds of the original's payments that corrections still standing do not use up, oldest first: what
     * settle() still takes of each (a withdrawn correction holds nothing back). With $unconfirmed, also those not confirmed
     * yet, but no failed one.
     *
     * @internal for CorrectionDecisions
     * @return list<array{id: string, amount_minor: int, left_minor: int, currency: string, created_at: ?string}>
     */
    public function refundsLeft(DbConnection $db, object $original, bool $unconfirmed = false): array
    {
        if (!$db->getSchemaBuilder()->hasTable('afina_refunds')) {
            return [];
        }

        $refunds = $db->table('afina_refunds')->whereIn('payment_id', $this->relatedPayments($db, $original))
            ->where('status', $unconfirmed ? '!=' : '=', $unconfirmed ? 'failed' : 'confirmed')->orderBy('id')
            ->get(['uuid', 'amount_minor', 'currency', ...self::createdColumns($db)])->all();
        $used = $this->standing($refunds === [] ? [] : $this->refundSettlements($db, array_column($refunds, 'uuid')));
        $left = [];

        foreach ($refunds as $r) {
            if (($open = (int) $r->amount_minor - ($used[$r->uuid] ?? 0)) > 0) {
                $left[] = ['id' => (string) $r->uuid, 'amount_minor' => (int) $r->amount_minor, 'left_minor' => $open, 'currency' => (string) $r->currency,
                    'created_at' => self::createdAt($r)];
            }
        }

        return $left;
    }

    /**
     * What corrections that stand settled of each refund.
     *
     * @param list<array{refund: string, amount: int, withdrawn: bool}> $settlements as refundSettlements()
     * @return array<string, int>
     */
    private function standing(array $settlements): array
    {
        $used = [];

        foreach ($settlements as $s) {
            $used[$s['refund']] = ($used[$s['refund']] ?? 0) + ($s['withdrawn'] ? 0 : $s['amount']);
        }

        return $used;
    }

    /**
     * Settlements of the refunds, of any correction: untagged or tagged, or made outside aFina and identified as one since.
     * `amount` is how much of the settlement is the refund, `freed` what a withdrawn correction no longer holds of that,
     * `moved` the part of `freed` a correction that stands took over.
     *
     * @param list<string> $uuids
     * @return list<array{refund: string, correction: int, amount: int, withdrawn: bool, freed: int, moved: int}>
     */
    private function refundSettlements(DbConnection $db, array $uuids): array
    {
        $rows = [];
        $traces = $this->tracesMoves($db);
        $of = static fn () => $db->table('afina_document_correction_settlements as s')->join('afina_document_corrections as c', 'c.id', '=', 's.correction_id');

        // Chunked: one OR per refund would exceed the SQL expression depth limit of a large history.
        foreach (array_chunk($uuids, 100) as $chunk) {
            $rows = array_merge($rows, $of()->where('s.kind', Settlement::REFUND)->where(static function ($q) use ($chunk) {
                    $q->whereIn('s.ref', $chunk);

                    foreach ($chunk as $uuid) {
                        $q->orWhere('s.ref', 'like', $uuid . '#%');
                    }
                })->get(['s.id', 's.kind', 's.ref', 's.amount_minor', 's.correction_id', 'c.status'])->all(), !$traces ? []
                : $of()->where('s.kind', Settlement::EXTERNAL_REFUND)->whereIn('s.refund_uuid', $chunk)
                    ->get(['s.id', 's.kind', 's.ref', 's.refund_uuid', 's.refund_minor', 's.amount_minor', 's.correction_id', 'c.status'])->all());
        }

        $moves = $this->moves($db, array_map(static fn (object $r) => (int) $r->id, array_filter($rows, static fn (object $r) => $r->status === CorrectionRecord::WITHDRAWN)));
        $out = [];

        foreach ($rows as $r) {
            $refund = self::refundOf($r);

            if ($refund !== null && in_array($refund, $uuids, true)) {
                $moved = $moves[(int) $r->id] ?? ['freed' => 0, 'refund' => 0];
                // Moved as money of no refund while the refund was failed: gone all the same.
                $freed = max($moved['refund'], self::refundMinorOf($r) - ((int) $r->amount_minor - $moved['freed']));
                $out[] = ['refund' => $refund, 'correction' => (int) $r->correction_id, 'amount' => self::refundMinorOf($r), 'withdrawn' => $r->status === CorrectionRecord::WITHDRAWN,
                    'freed' => $freed, 'moved' => $moves[(int) $r->id]['moved'] ?? 0];
            }
        }

        return $out;
    }

    /**
     * What withdrawn corrections no longer hold of these settlements, by settlement row id; one with nothing freed is left out.
     * `refund` is how much of `freed` was the aFina refund, `moved` the part of `refund` a correction that stands took over
     * and still holds as that refund: it may have failed, and the settlement be identified as another one since.
     *
     * @internal for the ledger
     * @param list<int> $ids
     * @return array<int, array{freed: int, refund: int, moved: int}>
     */
    public function moves(DbConnection $db, array $ids): array
    {
        $out = [];

        foreach ($ids === [] || !$this->tracesMoves($db) ? [] : array_chunk(array_values($ids), 500) as $chunk) {
            $rows = $db->table(self::MOVES . ' as m')->leftJoin('afina_document_correction_settlements as t', 't.id', '=', 'm.to_settlement_id')
                ->leftJoin('afina_document_corrections as c', 'c.id', '=', 't.correction_id')->join('afina_document_correction_settlements as f', 'f.id', '=', 'm.from_settlement_id')
                ->whereIn('m.from_settlement_id', $chunk)
                ->get(['m.from_settlement_id', 'm.amount_minor', 'm.refund_minor', 'c.status', 'f.kind', 'f.ref', 'f.refund_uuid', 't.kind as to_kind', 't.ref as to_ref', 't.refund_uuid as to_refund']);

            foreach ($rows as $m) {
                $sum = $out[(int) $m->from_settlement_id] ?? ['freed' => 0, 'refund' => 0, 'moved' => 0];
                $standing = $m->status === CorrectionRecord::ISSUED
                    && self::refundOf($m) === self::refundOf((object) ['kind' => $m->to_kind, 'ref' => $m->to_ref, 'refund_uuid' => $m->to_refund]);
                $out[(int) $m->from_settlement_id] = ['freed' => $sum['freed'] + (int) $m->amount_minor, 'refund' => $sum['refund'] + (int) $m->refund_minor,
                    'moved' => $sum['moved'] + ($standing ? (int) $m->refund_minor : 0)];
            }
        }

        return $out;
    }

    /**
     * The refund a settlement row names or was identified as.
     *
     * @internal for the ledger
     */
    public static function refundOf(object $row): ?string
    {
        return $row->kind === Settlement::REFUND ? Settlement::refundId((string) $row->ref) : ($row->refund_uuid ?? null);
    }

    /**
     * How much of a settlement row is that refund.
     *
     * @internal for the ledger
     */
    public static function refundMinorOf(object $row): int
    {
        return (int) ($row->kind === Settlement::REFUND ? $row->amount_minor : $row->refund_minor ?? 0);
    }

    /**
     * Ids of aFina payments linked to the original or made for one of its orders.
     *
     * @internal for the ledger
     * @return list<int>
     */
    public function relatedPayments(DbConnection $db, object $original): array
    {
        if (!$db->getSchemaBuilder()->hasTable('afina_payments')) {
            return [];
        }

        $links = $db->table('afina_document_links')->where('document_id', $original->id)->whereIn('type', [DocumentLink::ORDER, DocumentLink::PAYMENT])->get()->all();
        $uuids = array_map(static fn (object $l) => $l->target_id, array_filter($links, static fn (object $l) => $l->type === DocumentLink::PAYMENT && $l->relation !== 'refund'));
        $orders = array_filter($links, static fn (object $l) => $l->type === DocumentLink::ORDER);

        if ($uuids === [] && $orders === []) {
            return [];
        }

        return $db->table('afina_payments')->where('environment', $original->environment)
            ->where(static function ($q) use ($uuids, $orders) {
                $q->whereIn('uuid', array_values($uuids));

                foreach ($orders as $o) {
                    $q->orWhere(static fn ($w) => $w->where('commerce_source', $o->source)->where('order_local_type', $o->local_type)->where('order_local_id', $o->target_id));
                }
            })->pluck('id')->map(static fn ($id) => (int) $id)->all();
    }

    /**
     * @internal for the ledger
     * @param list<object> $rows
     * @return list<CorrectionRecord>
     */
    public function records(DbConnection $db, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $ids = array_map(static fn (object $r) => (int) $r->id, $rows);
        $docs = $db->table('afina_documents')->whereIn('id', array_filter([...array_column($rows, 'original_id'), ...array_column($rows, 'document_id')]))
            ->pluck('uuid', 'id')->all();
        $named = $db->table('afina_document_corrections')->whereIn('id', array_filter(array_merge(...array_map(static fn (object $r) => [$r->reissued_as_id ?? null, $r->replaced_by_id ?? null], $rows))))
            ->pluck('uuid', 'id')->all();
        $lines = [];

        foreach ($db->table('afina_document_correction_lines')->whereIn('correction_id', $ids)->orderBy('id')->get() as $l) {
            $lines[(int) $l->correction_id][] = CorrectionLine::fromRow($l);
        }

        $settlements = [];
        $hasRefunds = $db->getSchemaBuilder()->hasTable('afina_refunds');

        $settled = $db->table('afina_document_correction_settlements')->whereIn('correction_id', $ids)->orderBy('id')->get()->all();
        $withdrawn = array_filter($rows, static fn (object $r) => $r->status === CorrectionRecord::WITHDRAWN) !== [];
        $moves = $withdrawn ? $this->moves($db, array_map(static fn (object $s) => (int) $s->id, $settled)) : [];

        // `unknown` counts releases whose hand-over is not stored: their settlement's sum cannot be told.
        $releases = $moves === [] || !$db->getSchemaBuilder()->hasTable(self::DECISIONS) ? [] : $db->table(self::DECISIONS)->whereIn('correction_id', $ids)->where('action', 'release')
            ->groupBy('settlement_id')->selectRaw('settlement_id, ' . ($this->tracesHandOvers($db) ? 'sum(handed_over_minor) as minor, count(*) - count(handed_over_minor) as unknown'
                : '0 as minor, count(*) as unknown'))->get()->keyBy('settlement_id')->all();

        foreach ($settled as $s) {
            $status = SettlementRecord::SETTLED;

            if ($s->kind === Settlement::REFUND) {
                $refundId = Settlement::refundId((string) $s->ref);
                $refund = $hasRefunds && $refundId !== null ? $db->table('afina_refunds')->where('uuid', $refundId)->value('status') : null;
                $status = match ($refund) {
                    'confirmed' => SettlementRecord::SETTLED,
                    'failed' => SettlementRecord::VOID,
                    default => SettlementRecord::PENDING,
                };
            }

            $released = $releases[(int) $s->id] ?? null;
            $handedOver = match (true) {
                $released === null || in_array($s->kind, [Settlement::REFUND, Settlement::APPLIED], true) => 0,
                (int) $released->unknown > 0 => null,
                default => (int) $released->minor,
            };

            $settlements[(int) $s->correction_id][] = new SettlementRecord((string) $s->uuid, (string) $s->kind, (string) $s->ref, (int) $s->amount_minor,
                (string) $s->currency, $status, self::day($s->settled_on), $s->evidence, $s->actor, (string) self::time($s->created_at), $s->refund_uuid ?? null, $moves[(int) $s->id]['freed'] ?? 0,
                (int) ($s->refund_minor ?? 0), $moves[(int) $s->id]['refund'] ?? 0, $handedOver);
        }

        return array_map(static fn (object $r) => new CorrectionRecord(
            (string) $r->uuid,
            (string) $docs[$r->original_id],
            $r->document_id === null ? null : (string) $docs[$r->document_id],
            (string) $r->source,
            (string) $r->correction_key,
            (string) $r->relation,
            (string) $r->direction,
            (string) $r->currency,
            (int) $r->net_minor,
            (string) $r->status,
            (string) $r->route,
            $r->blocked_code,
            self::day($r->issued_on),
            $r->evidence,
            $r->actor,
            $r->reason_code,
            (string) self::time($r->status_at),
            $lines[(int) $r->id] ?? [],
            $settlements[(int) $r->id] ?? [],
            $r->withdrawn_reason ?? null,
            $r->withdrawn_by ?? null,
            $r->document_external_id ?? null,
            ($r->reissued_as_id ?? null) === null ? null : (string) $named[$r->reissued_as_id],
            ($r->replaced_by_id ?? null) === null ? null : (string) $named[$r->replaced_by_id],
        ), $rows);
    }

    private static function day(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 10);
    }

    private static function time(mixed $value): ?string
    {
        return $value === null ? null : Timestamp::format(Carbon::parse((string) $value, 'UTC'));
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
