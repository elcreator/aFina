<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\Documents\Corrections\CorrectionDecisions;
use Elcreator\aFina\Documents\Corrections\CorrectionDuty;
use Elcreator\aFina\Documents\Corrections\CorrectionException;
use Elcreator\aFina\Documents\Corrections\CorrectionQueries;
use Elcreator\aFina\Documents\Corrections\CorrectionRecord;
use Elcreator\aFina\Documents\Corrections\MirroredRefund;
use Elcreator\aFina\Documents\Corrections\Settlement;
use Elcreator\aFina\Documents\Corrections\SettlementRecord;
use Elcreator\aFina\Documents\DocumentDates;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\ObservationStore;
use Elcreator\aFina\Documents\RecordedObservation;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Container\Container;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * The corrections of documents on the manager's Documents tab: where they stand, what is still owed around them, and a
 * person's decisions about them ({@see CorrectionDecisions}). Reading needs afina_view, a decision afina_refund and a
 * confirmation; its reason may be left out, except when money is handed over to external settlement. Decisions are taken in the manager only, never by an agent, and the actor is
 * always the signed-in manager. No decision moves money.
 */
final class CorrectionAdmin
{
    /** Documents a refund of their order is a duty of, even with no correction yet. */
    private const CORRECTED_KINDS = [LegalDocument::INVOICE, LegalDocument::ADVANCE_INVOICE, LegalDocument::TAX_INVOICE];

    public function __construct(private Container $app, private Access $access, private LoggerInterface $logger, private ?WriteGate $gate = null)
    {
    }

    /**
     * The corrections, duties and mirrored refunds of these documents, by document id; a document with none is left out.
     *
     * @param list<LegalDocument> $documents
     * @param array<string, int> $ids afina_documents.id by document id
     * @param bool $personal whether evidence, notes and who decided are shown
     * @return array<string, array<string, mixed>>
     */
    public function of(array $documents, array $ids, bool $personal): array
    {
        $this->access->require(Permissions::VIEW);
        $queries = $this->queries();

        if ($documents === [] || !$queries->installed()) {
            return [];
        }

        $decisions = $this->decisions();
        $stored = $decisions->installed();
        $out = [];

        foreach ($this->concerned($documents, $ids) as $documentId) {
            $position = $queries->position($documentId);

            if ($position === null || ($position->corrections === [] && $position->duties === [] && $position->mirrored === [])) {
                continue;
            }

            $options = $stored && $position->corrections !== [] ? $decisions->options($documentId) : [];
            $history = $stored && $position->corrections !== [] ? $decisions->history(array_map(static fn (CorrectionRecord $r) => $r->id, $position->corrections)) : [];
            $out[$documentId] = [
                'currency' => $position->currency,
                'original_minor' => $position->originalMinor,
                'remaining_minor' => $position->remainingMinor,
                'closed' => $position->closed,
                'duties' => array_map(static fn (CorrectionDuty $d) => get_object_vars($d), $position->duties),
                'mirrored' => array_map(static fn (MirroredRefund $r) => get_object_vars($r), $position->mirrored),
                'corrections' => array_map(fn (CorrectionRecord $r) => $this->shown($r, $personal) + [
                    'options' => $options[$r->id] ?? null,
                    'decisions' => array_map(static fn (array $d) => self::decided($d, $personal), $history[$r->id] ?? []),
                ], $position->corrections),
                'numbers' => $this->numbers($position->corrections, $position->duties),
            ];
        }

        return $out;
    }

    /**
     * Records what settled a credit: `with` refund (an aFina refund of the document's payments), outside (money returned
     * elsewhere, with a day and evidence) or applied (it lowered what the document itself had open).
     *
     * @param array<string, mixed> $a correction, seen, with, refund, amount, settled_on, evidence, reason, confirm
     * @return array{correction: string, settlement: array<string, mixed>}
     */
    public function settle(array $a): array
    {
        [$id, $seen, $note] = $this->begin($a);
        $with = $this->text($a, 'with', 16);
        $actor = $this->access->actorId();

        if (!in_array($with, ['refund', 'outside', 'applied'], true)) {
            throw AdminFailure::invalid('with', 'with is one of refund, outside, applied.');
        }

        if ($with === 'refund') {
            $refund = strtolower($this->needed($a, 'refund', 36));
            $call = static fn (CorrectionDecisions $d) => $d->settleWithRefund($id, $refund, $seen, $actor, $note);
        } elseif ($with === 'applied') {
            $call = static fn (CorrectionDecisions $d) => $d->applyToDocument($id, $seen, $actor, $note);
        } else {
            $amount = $this->amount($a, $id);
            $day = $this->needed($a, 'settled_on', 10);
            $evidence = $this->needed($a, 'evidence', 191);

            if (!DocumentDates::date($day)) {
                throw AdminFailure::invalid('settled_on', 'settled_on is the day the money went back, YYYY-MM-DD.');
            }

            $call = static fn (CorrectionDecisions $d) => $d->settleOutside($id, $amount, $day, $evidence, $seen, $actor, $note);
        }

        $settled = $this->decide('settle', $id, $a, $call);

        return ['correction' => $id, 'settlement' => ['id' => $settled->id, 'kind' => $settled->kind, 'amount_minor' => $settled->amountMinor, 'currency' => $settled->currency]];
    }

    /**
     * Records a reserved correction as issued by hand, as the document with that number.
     *
     * @param array<string, mixed> $a correction, seen, number, evidence, reason, confirm
     * @return array{correction: string, status: string}
     */
    public function record(array $a): array
    {
        [$id, $seen, $note] = $this->begin($a);
        $number = $this->needed($a, 'number', 191);
        $evidence = $this->needed($a, 'evidence', 191);
        $record = $this->decide('record', $id, $a, fn (CorrectionDecisions $d) => $d->recordIssued($id, $number, $evidence, $seen, $this->access->actorId(), $note));

        return ['correction' => $id, 'status' => $record->status];
    }

    /**
     * Takes back a blocked reservation: no correction is due for it.
     *
     * @param array<string, mixed> $a correction, seen, reason_code, reason, confirm
     * @return array{correction: string, status: string}
     */
    public function abandon(array $a): array
    {
        [$id, $seen, $note] = $this->begin($a);
        $code = $this->needed($a, 'reason_code', 64);

        if (!in_array($code, CorrectionDecisions::ABANDON_REASONS, true)) {
            throw AdminFailure::invalid('reason_code', 'reason_code is one of ' . implode(', ', CorrectionDecisions::ABANDON_REASONS) . '.');
        }

        $record = $this->decide('abandon', $id, $a, fn (CorrectionDecisions $d) => $d->abandon($id, $code, $seen, $this->access->actorId(), $note));

        return ['correction' => $id, 'status' => $record->status];
    }

    /**
     * The money a withdrawn correction still holds settled another correction of the document.
     *
     * @param array<string, mixed> $a correction, seen, settlement, target, reason, confirm
     * @return array{correction: string, target: string, settlement: array<string, mixed>}
     */
    public function move(array $a): array
    {
        [$id, $seen, $note] = $this->begin($a);
        $settlement = strtolower($this->needed($a, 'settlement', 36));
        $target = strtolower($this->needed($a, 'target', 36));
        $moved = $this->decide('move', $id, $a, fn (CorrectionDecisions $d) => $d->move($id, $settlement, $target, $seen, $this->access->actorId(), $note));

        return ['correction' => $id, 'target' => $target, 'settlement' => ['id' => $moved->id, 'kind' => $moved->kind, 'amount_minor' => $moved->amountMinor, 'currency' => $moved->currency]];
    }

    /**
     * The money a withdrawn correction still holds belongs to no correction of the document. Money that is no aFina refund
     * is handed over to external settlement, for which the reason is required.
     *
     * @param array<string, mixed> $a correction, seen, settlement, reason, confirm
     * @return array{correction: string, settlement: string, handed_over_minor: int}
     */
    public function release(array $a): array
    {
        [$id, $seen, $note] = $this->begin($a);
        $settlement = strtolower($this->needed($a, 'settlement', 36));
        // Taken from the decision itself: reading the history again could find a later decision of someone else.
        $handedOver = 0;
        $this->decide('release', $id, $a, function (CorrectionDecisions $d) use ($id, $settlement, $seen, $note, &$handedOver) {
            return $d->release($id, $settlement, $seen, $this->access->actorId(), $note, $handedOver);
        });

        return ['correction' => $id, 'settlement' => $settlement, 'handed_over_minor' => $handedOver];
    }

    /**
     * @param array<string, mixed> $a
     * @return array{0: string, 1: string, 2: ?string} the correction, what the person saw and the note
     */
    private function begin(array $a): array
    {
        $this->gate?->check(true);

        // The channel first: an agent is refused whatever its owner may do.
        if ($this->access->channel !== Access::MANAGER) {
            throw AdminFailure::refused('Only a person decides about corrections: on the Documents tab of the manager.', 403);
        }

        $this->access->require(Permissions::REFUND);
        $id = strtolower($this->needed($a, 'correction', 36));

        if (!$this->decisions()->installed()) {
            throw AdminFailure::refused('aFina has no corrections tables on this site; run the migrations.');
        }

        $note = $this->text($a, 'reason', CorrectionDecisions::NOTE_MAX);

        return [$id, $this->needed($a, 'seen', 64), $note === '' ? null : $note];
    }

    /**
     * @template T of CorrectionRecord|SettlementRecord
     * @param array<string, mixed> $a
     * @param callable(CorrectionDecisions): T $call
     * @return T
     */
    private function decide(string $action, string $id, array $a, callable $call): CorrectionRecord|SettlementRecord
    {
        if (!filter_var($a['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw AdminFailure::invalid('confirm', $this->say('correction_unconfirmed', 'Confirm the decision with the amounts shown; nothing was stored.'));
        }

        $outcome = 'error';

        try {
            $result = $call($this->decisions());
            $outcome = 'stored';

            return $result;
        } catch (CorrectionException $e) {
            $outcome = $e->reason;
            $message = $this->say('correction_refused_' . $e->reason, $e->getMessage());

            throw match ($e->reason) {
                'correction_unknown' => AdminFailure::notFound($message),
                'changed' => AdminFailure::conflict($message),
                default => new AdminFailure('refused', $message, 409, ['refusal' => $e->reason]),
            };
        } catch (\InvalidArgumentException $e) {
            throw AdminFailure::invalid('correction', $e->getMessage());
        } finally {
            $this->logger->info('aFina correction decision', ['correction' => $id, 'action' => $action, 'actor_id' => $this->access->actorId(), 'outcome' => $outcome]);
        }
    }

    /** The amount typed, in the currency of the correction. @param array<string, mixed> $a */
    private function amount(array $a, string $correctionId): int
    {
        $record = $this->queries()->find($correctionId) ?? throw AdminFailure::notFound($this->say('correction_refused_correction_unknown', 'No such correction.'));

        try {
            $amount = Money::fromDecimalString($this->needed($a, 'amount', 24), $record->currency)->amount_minor;
        } catch (MoneyException) {
            $amount = 0;
        }

        return $amount > 0 ? $amount : throw AdminFailure::invalid('amount', "amount is a decimal number above zero in {$record->currency}, such as 50.00.");
    }

    /** Whether the ref of this kind is an id of aFina: that of other money is text of a person or package, as its evidence is. */
    private static function ownRef(string $kind): bool
    {
        return in_array($kind, [Settlement::REFUND, Settlement::OFFSET, Settlement::APPLIED], true);
    }

    /**
     * @param array<string, mixed> $d one entry of CorrectionDecisions::history()
     * @return array<string, mixed>
     */
    private static function decided(array $d, bool $personal): array
    {
        if ($personal) {
            return $d;
        }

        if ($d['settlement'] !== null && !self::ownRef($d['settlement']['kind'])) {
            $d['settlement']['ref'] = null;
        }

        return array_diff_key($d, ['evidence' => 1, 'note' => 1, 'actor' => 1]);
    }

    /** @return array<string, mixed> */
    private function shown(CorrectionRecord $r, bool $personal): array
    {
        return [
            'id' => $r->id,
            'document_id' => $r->documentId,
            'in_place' => $r->inPlace(),
            'source' => $r->source,
            'key' => $r->key,
            'relation' => $r->relation,
            'direction' => $r->direction,
            'currency' => $r->currency,
            'net_minor' => $r->netMinor,
            'outstanding_minor' => $r->outstandingMinor(),
            'status' => $r->status,
            'route' => $r->route,
            'blocked_code' => $r->blockedCode,
            'issued_on' => $r->issuedOn,
            'reason_code' => $r->withdrawnReason ?? $r->reasonCode,
            'replaced_by' => $r->replacedBy,
            'settlements' => array_map(static fn (SettlementRecord $s) => [
                'id' => $s->id, 'kind' => $s->kind, 'amount_minor' => $s->amountMinor, 'currency' => $s->currency, 'status' => $s->status, 'settled_on' => $s->settledOn,
                'freed_minor' => $s->freedMinor, 'handed_over_minor' => $s->handedOverMinor, 'identified_as' => $s->identifiedAs, 'identified_minor' => $s->identifiedMinor,
                'ref' => $personal || self::ownRef($s->kind) ? $s->ref : null,
            ] + ($personal ? ['evidence' => $s->evidence, 'actor' => $s->actor] : []), $r->settlements),
        ] + ($personal ? ['evidence' => $r->evidence, 'actor' => $r->withdrawnBy ?? $r->actor] : []);
    }

    /**
     * The documents that may have corrections or duties, so that the others cost no reads of their own: with a
     * correction, corrected by a recorded document or one seen in the service, or an invoice whose payment was refunded.
     *
     * @param list<LegalDocument> $documents
     * @param array<string, int> $ids
     * @return list<string>
     */
    private function concerned(array $documents, array $ids): array
    {
        $db = $this->db();
        $uuids = array_flip($ids);
        $found = $db->table('afina_document_corrections')->whereIn('original_id', array_values($ids))->distinct()->pluck('original_id')->map(static fn ($id) => $uuids[(int) $id])->all();
        $found = [...$found, ...$db->table('afina_document_links')->where('type', DocumentLink::DOCUMENT)->whereIn('relation', ['corrects', 'cancels', 'replaces'])
            ->whereIn('target_id', array_keys($ids))->distinct()->pluck('target_id')->all()];

        if (ObservationStore::installed($db)) {
            $found = [...$found, ...$db->table(ObservationStore::TABLE)->whereIn('document_id', array_values($ids))->where('kind', RecordedObservation::FOLLOWED)
                ->distinct()->pluck('document_id')->map(static fn ($id) => $uuids[(int) $id])->all()];
        }

        $invoices = array_values(array_filter($documents, static fn (LegalDocument $d) => in_array($d->kind, self::CORRECTED_KINDS, true)
            && ($d->statuses[DocumentStatus::LIFECYCLE] ?? null) !== DocumentStatus::DRAFT));

        return array_values(array_unique([...$found, ...$this->refunded($db, $invoices)]));
    }

    /**
     * Invoices with a confirmed refund of a payment linked to them or made for their orders.
     *
     * @param list<LegalDocument> $invoices
     * @return list<string>
     */
    private function refunded(DbConnection $db, array $invoices): array
    {
        if ($invoices === [] || !$db->getSchemaBuilder()->hasTable('afina_refunds')) {
            return [];
        }

        $links = $db->table('afina_document_links as l')->join('afina_documents as d', 'd.id', '=', 'l.document_id')->whereIn('d.uuid', array_map(static fn (LegalDocument $d) => $d->id, $invoices))
            ->whereIn('l.type', [DocumentLink::ORDER, DocumentLink::PAYMENT])->get(['d.uuid', 'l.type', 'l.target_id'])->all();
        $targets = static fn (string $type) => array_values(array_unique(array_map(static fn (object $l) => (string) $l->target_id, array_filter($links, static fn (object $l) => $l->type === $type))));
        $payments = $db->table('afina_payments as p')->join('afina_refunds as r', 'r.payment_id', '=', 'p.id')->where('r.status', 'confirmed')
            ->where(static fn ($q) => $q->whereIn('p.uuid', $targets(DocumentLink::PAYMENT))->orWhereIn('p.order_local_id', $targets(DocumentLink::ORDER)))
            ->distinct()->get(['p.uuid', 'p.order_local_id'])->all();
        // Only a first pass: position() reads the order's source, type and environment.
        $refunded = [DocumentLink::PAYMENT => array_column($payments, 'uuid'), DocumentLink::ORDER => array_map('strval', array_column($payments, 'order_local_id'))];

        return array_map(static fn (object $l) => (string) $l->uuid, array_values(array_filter($links, static fn (object $l) => in_array((string) $l->target_id, $refunded[$l->type], true))));
    }

    /**
     * Kind and number of the documents named by corrections and duties, by id.
     *
     * @param list<CorrectionRecord> $corrections
     * @param list<CorrectionDuty> $duties
     * @return array<string, array{kind: string, number: ?string}>
     */
    private function numbers(array $corrections, array $duties): array
    {
        $ids = array_values(array_unique(array_filter([...array_map(static fn (CorrectionRecord $r) => $r->documentId, $corrections), ...array_map(static fn (CorrectionDuty $d) => $d->documentId, $duties)])));

        return $ids === [] ? [] : $this->db()->table('afina_documents')->whereIn('uuid', $ids)->get(['uuid', 'kind', 'number'])
            ->mapWithKeys(static fn (object $d) => [(string) $d->uuid => ['kind' => (string) $d->kind, 'number' => $d->number]])->all();
    }

    private function say(string $key, string $fallback): string
    {
        $key = 'aFina::global.' . $key;
        $translator = $this->app->bound('translator') ? $this->app->make('translator') : null;

        foreach ($translator === null ? [] : array_unique([$translator->getLocale(), 'en']) as $locale) {
            if ($translator->has($key, $locale, false)) {
                return (string) $translator->get($key, [], $locale, false);
            }
        }

        return SecretMask::redact($fallback, 500);
    }

    /** @param array<string, mixed> $a */
    private function text(array $a, string $key, int $max): string
    {
        $value = is_scalar($a[$key] ?? null) ? trim((string) $a[$key]) : '';

        return strlen($value) <= $max && mb_check_encoding($value, 'UTF-8') ? $value : throw AdminFailure::invalid($key, "{$key} is text of at most {$max} bytes.");
    }

    /** @param array<string, mixed> $a */
    private function needed(array $a, string $key, int $max): string
    {
        $value = $this->text($a, $key, $max);

        return $value !== '' ? $value : throw AdminFailure::invalid($key, "{$key} is required.");
    }

    private function queries(): CorrectionQueries
    {
        return $this->app->bound(CorrectionQueries::class) ? $this->app->make(CorrectionQueries::class) : new CorrectionQueries();
    }

    private function decisions(): CorrectionDecisions
    {
        return $this->app->bound(CorrectionDecisions::class) ? $this->app->make(CorrectionDecisions::class) : new CorrectionDecisions($this->queries());
    }

    private function db(): DbConnection
    {
        return DB::connection();
    }
}
