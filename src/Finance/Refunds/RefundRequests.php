<?php

namespace Elcreator\aFina\Finance\Refunds;

use Carbon\Carbon;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Events\RefundRequestEvents;
use Elcreator\aFina\Payments\RefundRequestDecisions;
use Elcreator\aFina\Payments\RefundRequestException;
use Elcreator\aFina\Payments\RefundRequestRecord;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Refund requests: a customer (withdrawal, a trial that did not suit), the system or a package asks, a manager with
 * `afina_refund` approves or rejects, and an approval refunds through PaymentRefunder with the request as its key.
 * Nothing is approved automatically.
 *
 * requested → approved → refunded | failed, or requested → rejected | cancelled. An approval is stored before the refund
 * is sent; a refusal of PaymentRefunder (nothing reserved) puts the request back to `requested` with the refusal as its
 * error code. A refund still pending or unknown keeps the request `approved` until sync() sees its outcome. The refund is
 * reserved only while the request still holds the decision it was built from, so a stale approval never sends money.
 */
final class RefundRequests implements RefundRequestDecisions
{
    public const SOURCE = '/^[a-z][a-z0-9._-]{1,63}$/D';
    public const MAX_NOTE = 500;
    public const MAX_EVIDENCE_BYTES = 2000;

    /** @var \Closure(string): bool */
    private \Closure $permitted;
    private bool $timed = false;

    /**
     * @param (\Closure(string): bool)|null $permitted whether the current principal holds a permission; default: the signed-in manager
     * @param int $bankDays business days a sent refund usually takes to reach the buyer; announced with an approval
     */
    public function __construct(private PaymentRefunder $refunder, private EventPublisher $publisher, ?\Closure $permitted = null, private int $bankDays = 10)
    {
        $this->permitted = $permitted ?? static fn (string $permission): bool => (int) evo()->getLoginUserID('mgr') > 0
            && (bool) evo()->hasPermission($permission, 'mgr');
    }

    /**
     * Records a request, once per requester key of the source package: the same key returns the stored request, the same
     * key with another payment, amount, reason or requester is a conflict. Publishes `RefundRequested` with it.
     *
     * @param string $paymentId aFina payment uuid
     * @param int|null $amountMinor null: everything left to refund now (refunds in progress count as gone)
     * @param string $reasonCode one of RefundRequestRecord::REASONS
     * @param string $requestedBy one of RefundRequestRecord::REQUESTERS
     * @param string $source the requesting package, such as `afina-subscriptions`
     * @param string $requestKey the requester's stable key of this request
     * @param string $note a short text for the manager; no customer data (packages keep that and refer to it)
     * @param array<string, scalar> $evidence such as `waiver_acknowledged` => true or the time the customer withdrew
     * @throws RefundRequestException
     */
    public function create(string $paymentId, ?int $amountMinor, string $reasonCode, string $requestedBy, string $source, string $requestKey,
        string $note = '', array $evidence = []): RefundRequestRecord
    {
        self::check($amountMinor === null || $amountMinor > 0, 'amount', 'A refund request returns a positive amount.');
        self::check(in_array($reasonCode, RefundRequestRecord::REASONS, true), 'reason_code', 'Unknown refund request reason.');
        self::check(in_array($requestedBy, RefundRequestRecord::REQUESTERS, true), 'requested_by', 'Unknown refund requester.');
        self::check(preg_match(self::SOURCE, $source) === 1, 'source', 'A source is a package id.');
        self::check($requestKey !== '' && $requestKey === trim($requestKey) && strlen($requestKey) <= 191, 'request_key', 'A request key is 1 to 191 bytes.');
        self::check(mb_strlen($note) <= self::MAX_NOTE, 'note', 'The note is at most ' . self::MAX_NOTE . ' characters.');
        self::check(array_filter($evidence, static fn ($v, $k) => !is_string($k) || !is_scalar($v), ARRAY_FILTER_USE_BOTH) === []
            && strlen((string) json_encode($evidence)) <= self::MAX_EVIDENCE_BYTES, 'evidence', 'Evidence is a small map of names to scalar values.');

        try {
            $uuid = DB::transaction(function () use ($paymentId, $amountMinor, $reasonCode, $requestedBy, $source, $requestKey, $note, $evidence) {
                $payment = DB::table('afina_payments')->where('uuid', $paymentId)->lockForUpdate()->first()
                    ?? throw new RefundRequestException(RefundRequestException::NOT_FOUND, 'No such payment.', 'payment');
                $existing = DB::table('afina_refund_requests')->where('source', $source)->where('request_key', $requestKey)->first();

                if ($existing !== null) {
                    if ((int) $existing->payment_id !== (int) $payment->id || (bool) $existing->full !== ($amountMinor === null)
                        || ($amountMinor !== null && (int) $existing->amount_minor !== $amountMinor)
                        || $existing->reason_code !== $reasonCode || $existing->requested_by !== $requestedBy) {
                        throw new RefundRequestException(RefundRequestException::CONFLICT, 'This request key was used for another request.');
                    }

                    return (string) $existing->uuid;
                }

                $left = (int) $payment->captured_minor - (int) DB::table('afina_refunds')->where('payment_id', $payment->id)
                    ->whereIn('status', RefundStatus::RESERVING)->sum('amount_minor');
                self::check($left > 0 && ($amountMinor ?? $left) <= $left, 'amount', 'The amount is more than is left to refund.');
                $now = Carbon::now();
                $uuid = (string) Str::uuid();
                DB::table('afina_refund_requests')->insert([
                    'uuid' => $uuid,
                    'payment_id' => $payment->id,
                    'source' => $source,
                    'request_key' => $requestKey,
                    'status' => RefundRequestRecord::REQUESTED,
                    'amount_minor' => $amountMinor ?? $left,
                    'currency' => $payment->currency,
                    'full' => $amountMinor === null,
                    'reason_code' => $reasonCode,
                    'requested_by' => $requestedBy,
                    'note' => $note,
                    'evidence' => $evidence === [] ? null : json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    'updated_at' => $now,
                ] + $this->at('created_at', $now) + ($this->timed() ? EventTime::zone() : []));
                $this->publisher->publish(RefundRequestEvents::requested($this->row($uuid), $payment));

                return $uuid;
            });
        } catch (QueryException $e) {
            // The unique key, taken meanwhile for another payment.
            if (DB::table('afina_refund_requests')->where('source', $source)->where('request_key', $requestKey)->exists()) {
                throw new RefundRequestException(RefundRequestException::CONFLICT, 'This request key was used for another request.');
            }

            throw $e;
        }

        return $this->find($uuid);
    }

    public function approve(string $requestId, string $actorId, ?int $amountMinor = null, string $reason = ''): RefundRequestRecord
    {
        $this->authorize();
        self::check($amountMinor === null || $amountMinor > 0, 'amount', 'A refund returns a positive amount.');
        self::check(trim($actorId) !== '' && strlen($actorId) <= 64, 'actor', 'An actor id is 1 to 64 bytes.');

        $row = DB::transaction(function () use ($requestId, $actorId, $amountMinor, $reason) {
            $row = $this->locked($requestId);

            if ($row->status === RefundRequestRecord::REQUESTED) {
                self::check(($amountMinor ?? (int) $row->amount_minor) <= (int) $row->amount_minor, 'amount', 'An approval may lower the requested amount, never raise it.');
                DB::table('afina_refund_requests')->where('id', $row->id)->update([
                    'status' => RefundRequestRecord::APPROVED,
                    'approved_minor' => $amountMinor ?? (int) $row->amount_minor,
                    'decided_by' => $actorId,
                    'decision_reason' => mb_substr(trim($reason), 0, 500),
                    'error_code' => null,
                    'updated_at' => Carbon::now(),
                ] + $this->at('decided_at', Carbon::now()));

                return $this->row($requestId);
            }

            if (in_array($row->status, [RefundRequestRecord::REJECTED, RefundRequestRecord::CANCELLED], true)) {
                throw new RefundRequestException(RefundRequestException::CONFLICT, "The request is {$row->status}.");
            }

            return $row; // approved before: the stored decision wins over this call's arguments
        });

        if ($row->status !== RefundRequestRecord::APPROVED) {
            return $this->find($requestId);
        }

        $payment = DB::table('afina_payments')->where('id', $row->payment_id)->first();

        try {
            $outcome = $this->refunder->refund(new RefundInstruction((string) $payment->uuid, new Money((int) $row->approved_minor, (string) $row->currency),
                self::key($row), (string) $row->decided_by, self::refundReason($row), guard: fn () => $this->stillDecided($row)));
        } catch (RefundRefusedException $e) {
            // Under the payment lock the reservation takes too: a concurrent approval either reserved already (its refund
            // keeps the approval) or will find the reset decision in its guard and reserve nothing.
            DB::transaction(function () use ($row, $e) {
                DB::table('afina_payments')->where('id', $row->payment_id)->lockForUpdate()->first();
                // Only the decision this call was built from: a stale refusal never undoes a newer approval.
                self::sameDecision(DB::table('afina_refund_requests')->where('id', $row->id), $row)->whereNull('refund_uuid')
                    ->whereNotExists(static fn ($q) => $q->from('afina_refunds')->where('payment_id', $row->payment_id)->where('request_key', self::key($row)))->update([
                    'status' => RefundRequestRecord::REQUESTED, 'approved_minor' => null, 'decided_by' => null, 'decision_reason' => '',
                    'error_code' => $e->reason, 'updated_at' => Carbon::now(),
                ] + $this->at('decided_at', null));
            });

            throw new RefundRequestException(RefundRequestException::REFUSED, $e->getMessage(), refusal: $e->reason);
        }

        $this->attach($requestId, $payment, $outcome->refundId, $outcome->status, $outcome->errorCode);

        return $this->find($requestId);
    }

    /**
     * The reservation guard of an approval: the request is still approved with the decision the instruction was built
     * from. A stale call (reset, rejected or approved again meanwhile) reserves nothing and keeps the current decision.
     */
    private function stillDecided(object $row): void
    {
        if (!self::sameDecision(DB::table('afina_refund_requests')->where('id', $row->id), $row)->lockForUpdate()->exists()) {
            throw new RefundRequestException(RefundRequestException::CONFLICT, 'The decision of this request changed meanwhile.');
        }
    }

    /** Narrows a query of the request to its stored approval as $row holds it: amount, reason, actor and time. */
    private static function sameDecision(\Illuminate\Database\Query\Builder $query, object $row): \Illuminate\Database\Query\Builder
    {
        return $query->where('status', RefundRequestRecord::APPROVED)->where('approved_minor', (int) $row->approved_minor)
            ->where('decision_reason', (string) $row->decision_reason)->where('decided_by', $row->decided_by)->where('decided_at', $row->decided_at);
    }

    /**
     * Links an approved request to its refund and settles it by the refund's status; announced once, when first linked.
     * A refund still `requested` (reserved, never sent) stays unlinked so nothing tells the buyer money is on its way:
     * sync() links it once it was sent or failed.
     */
    private function attach(string $requestId, object $payment, string $refundId, string $refundStatus, ?string $errorCode): bool
    {
        if ($refundStatus === RefundStatus::REQUESTED) {
            return false;
        }

        return DB::transaction(function () use ($requestId, $payment, $refundId, $refundStatus, $errorCode) {
            $row = $this->locked($requestId);

            if ($row->status !== RefundRequestRecord::APPROVED) {
                return false;
            }

            DB::table('afina_refund_requests')->where('id', $row->id)->update(self::settled($refundStatus, $errorCode) + [
                'refund_uuid' => $refundId, 'updated_at' => Carbon::now(),
            ]);

            if ($row->refund_uuid === null) {
                $this->publisher->publish(RefundRequestEvents::decided($this->row($requestId), $payment, RefundRequestRecord::APPROVED, $this->bankDays, $refundStatus));
            }

            return true;
        });
    }

    public function reject(string $requestId, string $actorId, string $reason): RefundRequestRecord
    {
        $this->authorize();
        self::check(trim($reason) !== '', 'reason', 'A rejection needs a reason.');
        self::check(trim($actorId) !== '' && strlen($actorId) <= 64, 'actor', 'An actor id is 1 to 64 bytes.');

        DB::transaction(function () use ($requestId, $actorId, $reason) {
            $row = $this->locked($requestId);

            if ($row->status === RefundRequestRecord::REJECTED) {
                return;
            }

            if ($row->status !== RefundRequestRecord::REQUESTED) {
                throw new RefundRequestException(RefundRequestException::CONFLICT, "The request is {$row->status}.");
            }

            DB::table('afina_refund_requests')->where('id', $row->id)->update([
                'status' => RefundRequestRecord::REJECTED,
                'decided_by' => $actorId,
                'decision_reason' => mb_substr(trim($reason), 0, 500),
                'updated_at' => Carbon::now(),
            ] + $this->at('decided_at', Carbon::now()));
            $this->publisher->publish(RefundRequestEvents::decided($this->row($requestId), DB::table('afina_payments')->where('id', $row->payment_id)->first(),
                RefundRequestRecord::REJECTED));
        });

        return $this->find($requestId);
    }

    /**
     * The requester withdraws its own request while it waits; a cancelled one stays cancelled.
     *
     * @throws RefundRequestException
     */
    public function cancel(string $source, string $requestKey): RefundRequestRecord
    {
        $uuid = DB::table('afina_refund_requests')->where('source', $source)->where('request_key', $requestKey)->value('uuid')
            ?? throw new RefundRequestException(RefundRequestException::NOT_FOUND, 'No such refund request.');

        DB::transaction(function () use ($uuid) {
            $row = $this->locked((string) $uuid);

            if ($row->status === RefundRequestRecord::REQUESTED) {
                DB::table('afina_refund_requests')->where('id', $row->id)->update(['status' => RefundRequestRecord::CANCELLED, 'updated_at' => Carbon::now()]);
            } elseif ($row->status !== RefundRequestRecord::CANCELLED) {
                throw new RefundRequestException(RefundRequestException::CONFLICT, "The request is {$row->status}.");
            }
        });

        return $this->find((string) $uuid);
    }

    /** @throws RefundRequestException not found */
    public function find(string $requestId): RefundRequestRecord
    {
        return self::record($this->row($requestId) ?? throw new RefundRequestException(RefundRequestException::NOT_FOUND, 'No such refund request.', 'request'));
    }

    public function findByKey(string $source, string $requestKey): ?RefundRequestRecord
    {
        $uuid = DB::table('afina_refund_requests')->where('source', $source)->where('request_key', $requestKey)->value('uuid');

        return $uuid === null ? null : $this->find((string) $uuid);
    }

    /**
     * Moves approved requests whose refund settled later (a notification, afina:finance:recover) to refunded or failed,
     * and links an approval whose refund was reserved but never linked (the approving call died meanwhile) to that refund.
     *
     * @return int requests that changed
     */
    public function sync(int $limit = 100): int
    {
        $changed = 0;
        $after = 0;

        // Walked in pages by id: approvals that never reserved a refund (they wait for the manager) are passed over, and
        // only linked ones count against the limit, so they never keep later ones from being linked.
        while ($changed < max(1, $limit)) {
            $unlinked = DB::table('afina_refund_requests')->where('status', RefundRequestRecord::APPROVED)->whereNull('refund_uuid')
                ->where('id', '>', $after)->orderBy('id')->limit(max(1, $limit))->get(['id', 'uuid', 'payment_id'])->keyBy(static fn (object $q) => self::key($q));

            if ($unlinked->isEmpty()) {
                break;
            }

            $after = (int) $unlinked->last()->id;
            $refunds = DB::table('afina_refunds')->whereIn('request_key', $unlinked->keys()->all())->get(['uuid', 'payment_id', 'request_key', 'status', 'error_code']);

            foreach ($refunds as $r) {
                $q = $unlinked[$r->request_key];

                // The caller picks a refund's request_key, so the same key on another payment is not this request's refund.
                if ((int) $r->payment_id !== (int) $q->payment_id) {
                    continue;
                }
                $changed += $this->attach((string) $q->uuid, DB::table('afina_payments')->where('id', $q->payment_id)->first(), (string) $r->uuid,
                    (string) $r->status, $r->error_code === null ? null : (string) $r->error_code) ? 1 : 0;
            }
        }

        $rows = DB::table('afina_refund_requests as q')->join('afina_refunds as r', 'r.uuid', '=', 'q.refund_uuid')
            ->where('q.status', RefundRequestRecord::APPROVED)->whereIn('r.status', [RefundStatus::CONFIRMED, RefundStatus::FAILED])
            ->orderBy('q.id')->limit(max(1, $limit))->get(['q.id', 'r.status', 'r.error_code']);

        foreach ($rows as $row) {
            DB::table('afina_refund_requests')->where('id', $row->id)->where('status', RefundRequestRecord::APPROVED)
                ->update(self::settled((string) $row->status, $row->error_code === null ? null : (string) $row->error_code) + ['updated_at' => Carbon::now()]);
        }

        return $changed + count($rows);
    }

    /** The PaymentRefunder key of a request's refund. */
    public static function key(object $row): string
    {
        return 'afina.refund_request:' . $row->uuid;
    }

    private function authorize(): void
    {
        if (!($this->permitted)(Permissions::REFUND)) {
            throw new RefundRequestException(RefundRequestException::PERMISSION_DENIED, 'Deciding refund requests needs the afina_refund permission.');
        }
    }

    /** @return array<string, mixed> the columns of a time; the older one alone until the migration of the seconds ran */
    private function at(string $column, ?Carbon $at): array
    {
        return $this->timed() ? EventTime::columns($column, $at, EventTime::EARLIER) : [$column => $at];
    }

    private function timed(): bool
    {
        return $this->timed = $this->timed || DB::getSchemaBuilder()->hasColumns('afina_refund_requests', ['created_ts', 'decided_ts', 'day_zone', 'day_zone_from']);
    }

    private function locked(string $requestId): object
    {
        return DB::table('afina_refund_requests')->where('uuid', $requestId)->lockForUpdate()->first()
            ?? throw new RefundRequestException(RefundRequestException::NOT_FOUND, 'No such refund request.', 'request');
    }

    private function row(string $requestId): ?object
    {
        return DB::table('afina_refund_requests as q')->join('afina_payments as p', 'p.id', '=', 'q.payment_id')
            ->where('q.uuid', $requestId)->first(['q.*', 'p.uuid as payment_uuid']);
    }

    /** @return array<string, mixed> */
    private static function settled(string $refundStatus, ?string $errorCode): array
    {
        return match ($refundStatus) {
            RefundStatus::CONFIRMED => ['status' => RefundRequestRecord::REFUNDED, 'error_code' => null],
            RefundStatus::FAILED => ['status' => RefundRequestRecord::FAILED, 'error_code' => $errorCode],
            default => ['status' => RefundRequestRecord::APPROVED],
        };
    }

    /** Built from the stored request only, so a repeated approval sends PaymentRefunder the same instruction. */
    private static function refundReason(object $row): string
    {
        return 'refund request ' . $row->reason_code . ($row->decision_reason === '' ? '' : ': ' . $row->decision_reason);
    }

    private static function check(bool $ok, string $field, string $message): void
    {
        if (!$ok) {
            throw new RefundRequestException(RefundRequestException::INVALID, $message, $field);
        }
    }

    private static function record(object $r): RefundRequestRecord
    {
        $time = static fn (string $column) => ($at = EventTime::told($r, $column)) === null ? null : Timestamp::format($at);
        $evidence = $r->evidence === null ? [] : json_decode((string) $r->evidence, true);

        return new RefundRequestRecord(
            (string) $r->uuid,
            (string) $r->payment_uuid,
            (string) $r->status,
            (int) $r->amount_minor,
            (string) $r->currency,
            (bool) $r->full,
            (string) $r->reason_code,
            (string) $r->requested_by,
            (string) $r->source,
            (string) $r->request_key,
            (string) $r->note,
            is_array($evidence) ? $evidence : [],
            $r->approved_minor === null ? null : (int) $r->approved_minor,
            $r->refund_uuid === null ? null : (string) $r->refund_uuid,
            $r->decided_by === null ? null : (string) $r->decided_by,
            $time('decided_at'),
            (string) $r->decision_reason,
            $r->error_code === null ? null : (string) $r->error_code,
            $time('created_at'),
        );
    }
}
