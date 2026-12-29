<?php

namespace Elcreator\aFina\BuyerMail;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\DocumentChange;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\DocumentStatus;
use Elcreator\aFina\Documents\Issuers\DocumentIssuers;
use Elcreator\aFina\Documents\Issuers\IssuerAssignment;
use Elcreator\aFina\Documents\Issuers\IssuerDecision;
use Elcreator\aFina\Documents\Issuers\IssuerRegistry;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Documents\LegalDocument;
use Elcreator\aFina\Documents\RecordedObservation;
use Elcreator\aFina\Events\EventValidator;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Privacy\ErasurePepperException;
use Elcreator\aFina\Privacy\Erasures;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\Security\Actor;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Decides who e-mails the buyer about a document or a payment, and sees to it that it happens once. A package tells what
 * happened (documentIssued(), paymentCaptured()), asks claim() right before its service sends, and reports the end with
 * sent(), refused() or unknown(). The settings are read once, when the row is made. See docs/integration/buyer-mail.md.
 *
 * The unique key of the row lets one decision count, and the conditional update in claim() lets one worker send. A
 * claim that nobody reported in time becomes unconfirmed and is never handed out again. Only a person has one sent
 * again (resend()), as a row of its own.
 */
final class BuyerMails
{
    public const TABLE = 'afina_buyer_mails';
    /** The one the latest migration adds last. @internal */
    public const LAST_COLUMN = 'ordered_ts';

    /** What happened longer ago is history and is not e-mailed. */
    public const HISTORY_SECONDS = 7 * 86400;
    /** How long an e-mail is tried: since the issue of a document, or since a payment was first told. */
    public const GIVE_UP_SECONDS = 3 * 86400;
    /** How long an invoice issued on payment waits to be marked as paid, since its issue. */
    public const PAID_WAIT_SECONDS = 3600;
    /** How long a claimed e-mail may take before it counts as unconfirmed. */
    public const LEASE_SECONDS = 900;
    /** How long after an erasure tidy() looks for what it left, and how near to it that was decided or claimed (an hour of a clock change included). */
    private const ERASURE_LOOK_BACK_SECONDS = 7 * 86400;
    private const ERASURE_NEAR_SECONDS = 2 * 3600;

    /** Until an e-mail about a cancelled order is looked at again. */
    private const HOLD_SECONDS = 900;
    /** Order statuses of sCommerce: deleted, cancelled, failed. */
    private const CANCELLED_STATUSES = [0, 9, 13];

    /** Issuers without {@see DeclaresBuyerMail} whose orders are not e-mailed about: they deliver the documents themselves. */
    public const NOT_MAILED = ['efaktura'];

    private const DOCUMENT_PURPOSES = [
        LegalDocument::INVOICE => BuyerMail::INVOICE,
        LegalDocument::ADVANCE_INVOICE => BuyerMail::PROFORMA,
        LegalDocument::CREDIT_NOTE => BuyerMail::CORRECTION,
    ];

    /** The states in which the buyer got the e-mail, will get it, or may have got it. */
    private const LIVE = [BuyerMail::WAITING, BuyerMail::SENDING, BuyerMail::SENT, BuyerMail::UNCONFIRMED];

    /**
     * Reasons not to send that a person may overrule. Not `off` and `no_sender`: such a row does not tell whether a person
     * made the document, which is never e-mailed.
     */
    private const OVERRULED = [BuyerMail::HISTORY, BuyerMail::TOO_LATE, BuyerMail::NO_ADDRESS, BuyerMail::SENT_ELSEWHERE, BuyerMail::NOT_WANTED];

    /** The columns of a proposal that is settled. */
    public const NO_PROPOSAL = ['proposed_ts' => null, 'proposed_by' => null, 'proposed_reason' => null];

    public function __construct(
        private BuyerMailSetting $settings,
        private BuyerMailSenders $senders,
        private DocumentQueries $documents,
        private DocumentIssuers $issuers,
        private IssuerRegistry $registry,
        private Erasures $erasures = new Erasures(),
        private ?string $connection = null,
    ) {
    }

    /**
     * A document recorded with DocumentRegistry was issued. Repeat the call as often as you like: the first decision
     * stays, only an invoice that waited to be paid is due at once when $awaitsPayment is false now, a service that could
     * not send is asked again, and an e-mail that still waits is closed by $sentElsewhere or, for a proforma, by $paid.
     *
     * @param string $documentId the aFina document
     * @param OrderSnapshot $order the first order the document is linked to
     * @param bool $backfill it came with an import of history
     * @param bool $madeByPerson a person made it in the service; false for one the package asked for, also when it was found again after a lost answer
     * @param ?\DateTimeInterface $causedAt when what caused the document happened, such as the payment; null: its issue
     * @param bool $awaitsPayment an invoice issued because of a payment that the service does not show as paid yet
     * @param ?string $zone the IANA zone the issue is told in; null for the website's
     * @param ?bool $paid whether the service shows the invoice or the proforma as paid; null: not known, then an invoice is once it no longer
     *        $awaitsPayment. A proforma known as paid is not e-mailed any more
     * @param bool $sentElsewhere the service shows that somebody e-mailed the document without aFina. What a person has sent again is still sent
     * @throws BuyerMailException for an unknown document or another order, or inside a transaction
     * @throws ErasurePepperException when it cannot be told whether the buyer was erased; nothing is decided then
     */
    public function documentIssued(string $documentId, OrderSnapshot $order, bool $backfill = false, bool $madeByPerson = false, ?\DateTimeInterface $causedAt = null,
        bool $awaitsPayment = false, ?string $zone = null, string $orderType = 'order', ?bool $paid = null, bool $sentElsewhere = false): BuyerMail
    {
        $this->outsideTransactions();
        $awaitsPayment = $awaitsPayment && $paid !== true;
        $document = $this->documents->find($documentId) ?? throw new BuyerMailException('Record the document with DocumentRegistry first.');
        $identity = OrderIdentity::of($order, $orderType);
        $link = $document->linksOf(DocumentLink::ORDER)[0] ?? null;

        // A document of several orders is e-mailed once.
        if ($link === null || $document->environment !== $identity->environment
            || [$link->source, $link->localType, $link->id] !== [$identity->source, $identity->localType, $identity->localId]) {
            throw new BuyerMailException('The order is not the first one the document is linked to.');
        }

        $purpose = $document->direction === LegalDocument::OUTBOUND ? self::DOCUMENT_PURPOSES[$document->kind] ?? '' : '';
        $why = match (true) {
            !$this->installed() => BuyerMail::NOT_READY,
            $purpose === '' => BuyerMail::NOT_MAILED_KIND,
            self::gone($document) => BuyerMail::DOCUMENT_GONE,
            $document->status() !== DocumentStatus::ISSUED => BuyerMail::NOT_ISSUED,
            default => null,
        };

        if ($why !== null) {
            return self::unrecorded($identity, $purpose, $document->id, $document->provider, $document->connectionId, $why);
        }

        $issued = new \DateTimeImmutable($document->issuedAt ?? $document->createdAt);
        $giveUp = EventTime::seconds($issued, EventTime::LATER) + self::GIVE_UP_SECONDS;
        $paidBy = $purpose === BuyerMail::INVOICE && $awaitsPayment ? EventTime::seconds($issued, EventTime::LATER) + self::PAID_WAIT_SECONDS : null;
        $cause = $causedAt !== null && $causedAt < $issued ? $causedAt : $issued;

        return $this->decide($identity, $order, $purpose, $document->id, $document->provider, $document->connectionId, $issued, $zone, $giveUp, $paidBy,
            fn () => match (true) {
                $madeByPerson => BuyerMail::MADE_BY_PERSON,
                $purpose === BuyerMail::PROFORMA && $paid === true => BuyerMail::PAID_ALREADY,
                $sentElsewhere => BuyerMail::SENT_ELSEWHERE,
                $backfill || self::isHistory($cause) => BuyerMail::HISTORY,
                $giveUp <= self::now() => BuyerMail::TOO_LATE,
                $this->barred($identity, $document->provider) => BuyerMail::ISSUER_BARS,
                default => null,
            }, $purpose === BuyerMail::CORRECTION ? false : $paid, $sentElsewhere);
    }

    /**
     * A payment of the order was captured and the package could thank for it. There is no thanks for an order whose
     * invoice is or will be e-mailed. Ask before you write the payment to a service that thanks by a flag on it.
     *
     * @param string $paymentId `payment_id` of the PaymentCaptured event, so that two packages name the same payment
     * @param OrderSnapshot $order the order it pays; the first one for a payment of several
     * @param string $provider the service that could send the thanks
     * @param ?bool $invoiceFollows whether an invoice for the payment is still to be issued; null: not known, then it is expected
     *        while the order has a service that issues, or may get one
     * @param ?string $zone the IANA zone the payment is told in; null for the website's
     * @throws BuyerMailException inside a transaction
     * @throws ErasurePepperException when it cannot be told whether the buyer was erased; nothing is decided then
     */
    public function paymentCaptured(string $paymentId, OrderSnapshot $order, string $provider, string $connectionId, \DateTimeInterface $capturedAt, bool $backfill = false,
        ?bool $invoiceFollows = null, ?string $zone = null, string $orderType = 'order'): BuyerMail
    {
        $this->outsideTransactions();

        // MySQL would cut what is too long instead of refusing it.
        if (!EventValidator::boundedString($paymentId, 1, 191) || preg_match(DocumentChange::PROVIDER, $provider) !== 1 || strlen($connectionId) > 64) {
            throw new \InvalidArgumentException('A payment has an id of 1 to 191 characters, a provider id and a connection id of at most 64 bytes.');
        }

        $identity = OrderIdentity::of($order, $orderType);

        if (!$this->installed()) {
            return self::unrecorded($identity, BuyerMail::PAYMENT_THANKS, $paymentId, $provider, $connectionId, BuyerMail::NOT_READY);
        }

        return $this->decide($identity, $order, BuyerMail::PAYMENT_THANKS, $paymentId, $provider, $connectionId, $capturedAt, $zone, self::now() + self::GIVE_UP_SECONDS, null,
            fn () => match (true) {
                $backfill || self::isHistory($capturedAt) => BuyerMail::HISTORY,
                $this->barred($identity, null) => BuyerMail::ISSUER_BARS,
                $this->invoiceCovers($identity) || $this->invoiceExpected($identity, $invoiceFollows) => BuyerMail::INVOICE_COVERS,
                default => null,
            });
    }

    /**
     * The right to send the e-mail now, for one caller. Null: do not send; find() tells why. Call it right before the
     * call to the service, outside database transactions, and report the end with the claim's token.
     *
     * @param string $by the provider whose service sends, or BuyerMail::AFINA
     * @param OrderSnapshot $order the order as it is now: it holds the recipient
     * @throws BuyerMailException for another order, or inside a transaction
     * @throws ErasurePepperException when it cannot be told whether the buyer was erased; it can be claimed later
     */
    public function claim(string $id, string $by, OrderSnapshot $order, string $orderType = 'order'): ?MailClaim
    {
        // A rollback after the call to the service would hand the e-mail out again.
        $this->outsideTransactions();
        $mail = $this->find($id);

        if ($mail === null) {
            return null;
        }

        if (OrderIdentity::of($order, $orderType)->toArray() !== $mail->order->toArray()) {
            throw new BuyerMailException('The e-mail is about another order.');
        }

        if ($mail->status !== BuyerMail::WAITING || ($by === BuyerMail::AFINA ? $mail->sender !== BuyerMail::AFINA : !$mail->isFor($by)) || $mail->dueAt?->getTimestamp() > self::now()) {
            return null;
        }

        if (!$this->stillWanted($mail, $order)) {
            return null;
        }

        $address = self::address($order);
        $token = (string) Str::uuid();
        $now = self::now();
        // The one statement that decides who sends.
        $won = $this->waiting($id)->where('provider', $mail->provider)->where('due_ts', '<=', $now)->where('give_up_ts', '>', $now)->update([
            'status' => BuyerMail::SENDING, 'token' => $token, 'reason' => null, 'error_code' => null, 'claimed_ts' => $now, 'lease_until_ts' => $now + self::LEASE_SECONDS,
            'attempts' => DB::raw('attempts + 1'), 'ordered_ts' => self::orderedAt($order)?->getTimestamp(),
        ] + $this->kept((string) $address)) === 1;

        // Asked again after the write: an erasure that ended meanwhile did not see the address, and an invoice may have been decided.
        $why = match (true) {
            !$won => null,
            $this->erased($mail->order, $order, $address) => BuyerMail::ERASED,
            $mail->purpose === BuyerMail::PAYMENT_THANKS && $this->invoiceCovers($mail->order) => BuyerMail::INVOICE_COVERS,
            $this->paidProforma($mail) => BuyerMail::PAID_ALREADY,
            default => null,
        };

        if ($why !== null) {
            $this->claimed($id, $token, [BuyerMail::SENDING])->update(self::skipped($why) + ['token' => null, 'lease_until_ts' => null]);

            return null;
        }

        return $won ? new MailClaim($id, $token, (string) $address, $this->find($id) ?? $mail) : null;
    }

    /**
     * Whether nothing happened since the decision that keeps a waiting e-mail from being sent. One that is not wanted any
     * more is closed; one about a document to pay of an order that is cancelled now waits, as the order may come back.
     *
     * @internal for claim() and BuyerMailRun
     * @throws ErasurePepperException when it cannot be told whether the buyer was erased
     */
    public function stillWanted(BuyerMail $mail, OrderSnapshot $order): bool
    {
        $document = $mail->purpose === BuyerMail::PAYMENT_THANKS ? null : $this->documents->find($mail->occasion);
        $address = self::address($order);
        $why = match (true) {
            $this->erased($mail->order, $order, $address) => BuyerMail::ERASED,
            // The order may have got its issuer since the decision.
            $this->barred($mail->order, $document?->provider) => BuyerMail::ISSUER_BARS,
            $mail->purpose === BuyerMail::PAYMENT_THANKS => $this->invoiceCovers($mail->order) ? BuyerMail::INVOICE_COVERS : null,
            $document === null || self::gone($document) || $this->seenGone($document->id) => BuyerMail::DOCUMENT_GONE,
            $this->paidProforma($mail) => BuyerMail::PAID_ALREADY,
            default => null,
        };

        if ($why === null && in_array($mail->purpose, [BuyerMail::INVOICE, BuyerMail::PROFORMA], true) && self::cancelled($order)) {
            $this->hold($mail->id);

            return false;
        }

        $why ??= $address === null ? BuyerMail::NO_ADDRESS : null;

        $why !== null && $this->skip($mail->id, $why);

        return $why === null;
    }

    /**
     * The e-mails aFina is to send or to have sent now, the longest due first. Only about orders of the shop: aFina
     * cannot read those of another type, whose ids may be the same.
     *
     * @internal for BuyerMailRun
     * @param list<string> $providers services aFina can call
     * @param list<string> $but ids looked at already
     * @return list<BuyerMail>
     */
    public function due(array $providers, int $limit, array $but = []): array
    {
        $now = self::now();

        return !$this->installed() ? [] : $this->table()->where('status', BuyerMail::WAITING)->where('due_ts', '<=', $now)->where('give_up_ts', '>', $now)->where('local_type', 'order')->whereNotIn('uuid', $but)
            ->where(static fn (Builder $q) => $q->where('sender', BuyerMail::AFINA)
                ->orWhere(static fn (Builder $q) => $q->where('sender', BuyerMail::SERVICE)->whereIn('provider', $providers)))
            ->orderBy('due_ts')->orderBy('id')->limit($limit)->get()->map(BuyerMail::fromRow(...))->all();
    }

    /** @internal closes a waiting e-mail that is not sent */
    public function skip(string $id, string $why): void
    {
        $this->waiting($id)->update(self::skipped($why));
    }

    /** @internal a waiting e-mail that cannot be prepared yet; $code tells why, as for refused() */
    public function postpone(string $id, string $code, int $seconds): void
    {
        $set = ['error_code' => self::code($code), 'due_ts' => self::now() + $seconds];
        // One that waited for the payment keeps saying so: again() knows by it that the payment came.
        $this->waiting($id)->where('reason', BuyerMail::AWAITS_PAYMENT)->update($set);
        $this->waiting($id)->where(static fn (Builder $q) => $q->whereNull('reason')->orWhere('reason', '!=', BuyerMail::AWAITS_PAYMENT))->update($set + ['reason' => BuyerMail::RETRY]);
    }

    /** A waiting e-mail about an order that is cancelled now. It is looked at again later, until it is given up. */
    private function hold(string $id): void
    {
        $due = ['due_ts' => self::now() + self::HOLD_SECONDS];
        // As in postpone(): the code tells it then.
        $this->waiting($id)->where('reason', BuyerMail::AWAITS_PAYMENT)->update($due + ['error_code' => BuyerMail::ORDER_CANCELLED]);
        $this->waiting($id)->where(static fn (Builder $q) => $q->whereNull('reason')->orWhere('reason', '!=', BuyerMail::AWAITS_PAYMENT))
            ->update($due + ['reason' => BuyerMail::ORDER_CANCELLED, 'error_code' => null]);
    }

    /** Whether the order is deleted, or cancelled or failed by the codes of sCommerce; those of another shop are its own. */
    private static function cancelled(OrderSnapshot $order): bool
    {
        return $order->deleted || ($order->source === OrderMapper::SOURCE && in_array($order->status, self::CANCELLED_STATUSES, true));
    }

    /** @internal a waiting e-mail this shop cannot tell to be its own; it stays due for the shop it belongs to */
    public function leave(string $id, string $code): void
    {
        $this->waiting($id)->whereNull('error_code')->update(['error_code' => self::code($code)]);
    }

    /** The service took the e-mail. Also counts after the claim became unconfirmed. Null for an unknown id. */
    public function sent(string $id, string $token): ?BuyerMail
    {
        return $this->report($id, $token, [BuyerMail::SENDING, BuyerMail::UNCONFIRMED], ['status' => BuyerMail::SENT, 'reason' => null, 'error_code' => null] + self::NO_PROPOSAL);
    }

    /**
     * The service refused for certain: nothing was sent.
     *
     * @param string $code a stable code of the sender, without personal data
     * @param ?\DateTimeInterface $retryAt when the same sender may claim it again, for a passing cause; null: never. Not
     *        for a claim that was unconfirmed before, and not past the time the e-mail is given up
     */
    public function refused(string $id, string $token, string $code, ?\DateTimeInterface $retryAt = null): ?BuyerMail
    {
        $code = self::code($code);

        if ($retryAt !== null) {
            $at = EventTime::seconds($retryAt, EventTime::LATER);
            // Somebody else e-mailed the document while it was claimed: not tried again.
            $this->claimed($id, $token, [BuyerMail::SENDING])->where('reason', BuyerMail::SENT_ELSEWHERE)->update(self::skipped(BuyerMail::SENT_ELSEWHERE) + ['error_code' => $code, 'token' => null, 'lease_until_ts' => null]);
            $this->claimed($id, $token, [BuyerMail::SENDING])->whereNull('reason')->where('give_up_ts', '>', $at)->where('lease_until_ts', '>=', self::now())
                ->update(['status' => BuyerMail::WAITING, 'reason' => BuyerMail::RETRY, 'error_code' => $code, 'due_ts' => $at, 'token' => null, 'lease_until_ts' => null]);
        }

        return $this->report($id, $token, [BuyerMail::SENDING, BuyerMail::UNCONFIRMED], ['status' => BuyerMail::FAILED, 'reason' => BuyerMail::REFUSED, 'error_code' => $code]);
    }

    /**
     * Nothing was sent, for certain, and nothing is to be: the service shows that the e-mail is not wanted any more.
     *
     * @param string $reason BuyerMail::PAID_ALREADY for a proforma, BuyerMail::SENT_ELSEWHERE, or a stable code of the sender without personal data
     */
    public function notWanted(string $id, string $token, string $reason): ?BuyerMail
    {
        $mail = $this->find($id);
        $paid = $reason === BuyerMail::PAID_ALREADY && $mail?->purpose === BuyerMail::PROFORMA;
        $known = $paid || $reason === BuyerMail::SENT_ELSEWHERE;
        $after = $this->report($id, $token, [BuyerMail::SENDING, BuyerMail::UNCONFIRMED], self::skipped($known ? $reason : BuyerMail::NOT_WANTED)
            + ['error_code' => $known ? null : self::code($reason)] + self::NO_PROPOSAL);

        if (!$paid || $after?->reason !== BuyerMail::PAID_ALREADY) {
            return $after;
        }

        $this->markPaid($mail->order->toArray() + ['purpose' => $mail->purpose, 'occasion' => $mail->occasion]);

        return $this->find($id);
    }

    /** The answer was lost: it may have been sent. It is not sent again by itself. */
    public function unknown(string $id, string $token, string $code = ''): ?BuyerMail
    {
        return $this->report($id, $token, [BuyerMail::SENDING], ['status' => BuyerMail::UNCONFIRMED, 'reason' => BuyerMail::NO_ANSWER, 'error_code' => $code === '' ? null : self::code($code)]);
    }

    /**
     * A person has an e-mail sent again: a new row, sent like any other, that names this one. The current settings say who
     * sends. Each e-mail is sent again once; after that the new one is.
     *
     * @throws BuyerMailException why it is not sent again, for a person to read
     */
    public function resend(string $id, string $actor, string $reason = ''): BuyerMail
    {
        if (Actor::isAgent($actor)) {
            throw new BuyerMailException('Only a person has an e-mail sent again.');
        }

        $sender = $this->resendSender($id);
        $new = (string) Str::uuid();
        $this->db()->transaction(function () use ($id, $new, $sender, $actor, $reason): void {
            $row = $this->table()->where('uuid', $id)->lockForUpdate()->first();
            $now = self::now();

            // The state it was looked at in is the one that is closed, so a second click finds nothing to do.
            if ($row === null || !self::repeatable($row)
                || $this->table()->where('uuid', $id)->where('status', $row->status)->whereNull('resent_ts')->update(['resent_ts' => $now] + self::NO_PROPOSAL) !== 1
                || $this->table()->insertOrIgnore([
                    'uuid' => $new, 'resend_of' => $id, 'resend_by' => mb_strcut($actor, 0, 64), 'resend_reason' => $reason === '' ? null : mb_strcut($reason, 0, 2000),
                    'status' => BuyerMail::WAITING, 'sender' => $sender['sender'], 'setting_version' => $sender['version'],
                    'decided_ts' => $now, 'due_ts' => $now, 'give_up_ts' => $now + self::GIVE_UP_SECONDS,
                ] + array_intersect_key((array) $row, array_flip(['environment', 'source', 'local_type', 'local_id', 'purpose', 'occasion', 'provider', 'connection_id',
                    'happened_ts', 'day_zone', 'day_zone_from', 'paid_ts', 'ordered_ts']))) !== 1) {
                throw new BuyerMailException('The e-mail changed meanwhile. Look at it again.');
            }
        });

        return $this->find($new) ?? throw new BuyerMailException('The e-mail was not stored.');
    }

    /**
     * Keeps the proposal of an agent to send an e-mail again, for a person to decide in Reviews. It replaces the one before.
     *
     * @throws BuyerMailException why it cannot be sent again
     */
    public function proposeResend(string $id, string $actor, string $reason): void
    {
        $seen = $this->resendSender($id);

        // Only in the state that was checked: a refused one may be waiting again by now.
        if ($this->table()->where('uuid', $id)->where('status', $seen['status'])->where('reason', $seen['reason'])->whereNull('resent_ts')->whereNull('erased_ts')->update([
            'proposed_ts' => self::now(), 'proposed_by' => mb_strcut($actor, 0, 64), 'proposed_reason' => mb_strcut($reason, 0, 2000),
        ]) !== 1) {
            throw new BuyerMailException('The e-mail changed meanwhile. Look at it again.');
        }
    }

    /**
     * Whether a person may be offered to send it again, by its row alone; resend() checks the rest.
     *
     * @internal
     */
    public static function repeatable(object $row): bool
    {
        return $row->resent_ts === null && $row->erased_ts === null && $row->local_type === 'order' && match ($row->status) {
            BuyerMail::SENT, BuyerMail::UNCONFIRMED, BuyerMail::FAILED => true,
            BuyerMail::SKIPPED => in_array($row->reason, self::OVERRULED, true),
            default => false,
        } && !($row->purpose === BuyerMail::PROFORMA && $row->paid_ts !== null);
    }

    /**
     * Who would send it now, and the state the e-mail was seen in.
     *
     * @return array{on: bool, sender: string, version: int, status: string, reason: ?string}
     * @throws BuyerMailException
     */
    private function resendSender(string $id): array
    {
        $mail = $this->find($id) ?? throw new BuyerMailException('There is no such e-mail.');
        $row = $this->table()->where('uuid', $id)->first();
        $document = $mail->purpose === BuyerMail::PAYMENT_THANKS ? null : $this->documents->find($mail->occasion);
        $set = $this->settings->of($mail->order->environment, $mail->purpose);
        $service = $this->senders->get($mail->provider);
        $why = match (true) {
            $row === null || !self::repeatable($row) => match (true) {
                ($row->resent_ts ?? null) !== null => 'It was sent again already. Look at the newer e-mail.',
                ($row->erased_ts ?? null) !== null => 'The data of the buyer was erased.',
                $mail->purpose === BuyerMail::PROFORMA && $mail->paid => 'The proforma is paid already, so the buyer is not asked to pay it again.',
                in_array($mail->status, [BuyerMail::WAITING, BuyerMail::SENDING], true) => 'It is still being sent.',
                default => 'An e-mail that was not sent for this reason cannot be sent by hand.',
            },
            $this->barred($mail->order, $document?->provider) => 'The service that issues for this order delivers its documents itself, so its buyers get no e-mails.',
            $mail->purpose !== BuyerMail::PAYMENT_THANKS && ($document === null || self::gone($document) || $this->seenGone($document->id)) => 'The document is cancelled, deleted or restricted.',
            $mail->purpose === BuyerMail::PAYMENT_THANKS && $this->invoiceMailed($mail->order) => 'The invoice of the order is e-mailed, so there is no separate thanks.',
            !$set['on'] || $set['sender'] === null => 'This kind of e-mail is off or has no sender. Set it in the E-mail tab first.',
            $set['sender'] === BuyerMail::AFINA => null,
            // Its package would never ask for the new row by itself.
            !$service instanceof SendsBuyerMail => 'The service ' . $mail->provider . ' cannot be asked to send it again. Send it from the service itself.',
            ($problem = $this->problem($mail->order->environment, $mail->provider, $mail->connectionId, $mail->purpose)) !== null => "The service {$mail->provider} cannot send it: {$problem}.",
            default => null,
        };

        return $why === null ? $set + ['status' => $row->status, 'reason' => $row->reason] : throw new BuyerMailException($why);
    }

    /** What was decided about an e-mail and how it ended; null for an unknown id. */
    public function find(string $id): ?BuyerMail
    {
        if (!$this->installed()) {
            return null;
        }

        $this->tidy($id);
        $row = $this->table()->where('uuid', $id)->first();

        return $row === null ? null : BuyerMail::fromRow($row);
    }

    /**
     * Closes what ran out of time: claims nobody reported become unconfirmed, e-mails not sent in time are given up.
     *
     * @param ?string $id only this one
     * @return int e-mails changed
     */
    public function tidy(?string $id = null): int
    {
        if (!$this->installed()) {
            return 0;
        }

        if ($id === null) {
            $this->finishErasures();
        }

        $now = self::now();
        $of = fn (string $status) => $this->table()->when($id !== null, static fn (Builder $q) => $q->where('uuid', $id))->where('status', $status);

        return $of(BuyerMail::SENDING)->where('lease_until_ts', '<', $now)->update(['status' => BuyerMail::UNCONFIRMED, 'reason' => BuyerMail::NO_ANSWER, 'settled_ts' => $now])
            + $of(BuyerMail::WAITING)->where('give_up_ts', '<=', $now)->update(self::skipped(BuyerMail::TOO_LATE));
    }

    /**
     * Removes the address and what a review said from e-mails to an erased buyer and gives up those that could still be sent.
     *
     * @internal for an erasure (Privacy\SubjectData)
     * @param list<int|string> $ids row ids
     */
    public static function forget(DbConnection $db, array $ids): void
    {
        $none = ['address_masked' => null, 'address_hash' => null]
            + ($ids !== [] && $db->getSchemaBuilder()->hasColumn(self::TABLE, 'review_reason') ? ['review_reason' => null] : []);
        $resends = $ids !== [] && $db->getSchemaBuilder()->hasColumn(self::TABLE, 'resent_ts');
        $none += $resends ? ['resend_reason' => null, 'erased_ts' => self::now()] + self::NO_PROPOSAL : [];

        foreach (array_chunk($ids, 500) as $chunk) {
            // Also one that a person has sent again since the rows were read.
            $again = $resends ? $db->table(self::TABLE)->whereIn('resend_of', $db->table(self::TABLE)->whereIn('id', $chunk)->pluck('uuid')->all())->pluck('id')->all() : [];
            $rows = static fn () => $db->table(self::TABLE)->whereIn('id', [...$chunk, ...$again]);
            $rows()->where(static fn (Builder $q) => $q->where('status', BuyerMail::WAITING)
                ->orWhere(static fn (Builder $q) => $q->where('status', BuyerMail::FAILED)->where('reason', BuyerMail::SERVICE_CANNOT)))
                ->update(self::skipped(BuyerMail::ERASED) + ['error_code' => null]);
            $rows()->update($none);
        }
    }

    /**
     * Clears what an erasure left when its process ended right after the commit: an e-mail decided at that moment was not
     * among its rows. The marks of the erasure tell, by the address or the order.
     */
    private function finishErasures(): void
    {
        $since = Carbon::now()->subSeconds(self::ERASURE_LOOK_BACK_SECONDS);

        foreach ($this->db()->table('afina_erasures')->where('created_at', '>=', $since)->pluck('created_at') as $at) {
            $at = Carbon::parse($at)->getTimestamp();
            $near = [$at - self::ERASURE_NEAR_SECONDS, $at + self::ERASURE_NEAR_SECONDS];
            // The address is written with the decision and again with the claim.
            $rows = $this->table()->whereNotNull('address_hash')->where(static fn (Builder $q) => $q->whereBetween('decided_ts', $near)->orWhereBetween('claimed_ts', $near))
                ->get(['id', 'address_hash', 'local_type', 'local_id', 'source', 'ordered_ts']);

            try {
                self::forget($this->db(), $rows->filter(fn (object $r) => ($r->ordered_ts === null ? $this->erasures->isHashErased($r->address_hash)
                        : $this->erasures->isHashErasedSince($r->address_hash, new \DateTimeImmutable('@' . (int) $r->ordered_ts)))
                    || $this->erasures->isLocalErased($r->local_type, (string) $r->local_id, $r->source))->pluck('id')->all());
            } catch (ErasurePepperException) {
                return; // Nothing is decided either until the pepper is back; the next run looks again.
            }
        }
    }

    public function installed(): bool
    {
        return $this->db()->getSchemaBuilder()->hasColumn(self::TABLE, self::LAST_COLUMN);
    }

    /** The address with only the first character of its name, as the log shows it. */
    public static function masked(#[\SensitiveParameter] string $address): string
    {
        [$name, $domain] = [Str::beforeLast($address, '@'), Str::afterLast($address, '@')];

        return mb_substr(mb_substr($name, 0, 1) . '***@' . $domain, 0, 254);
    }

    /**
     * @param \Closure(): ?string $skip why the e-mail is not sent although its purpose is on; null when it may be
     * @param ?bool $paid whether the invoice or the proforma is paid; null: not told
     * @param bool $elsewhere whether somebody e-mailed the document without aFina
     */
    private function decide(OrderIdentity $order, OrderSnapshot $snapshot, string $purpose, string $occasion, string $provider, string $connectionId, \DateTimeInterface $happenedAt,
        ?string $zone, int $giveUp, ?int $paidBy, \Closure $skip, ?bool $paid = false, bool $elsewhere = false): BuyerMail
    {
        $key = $order->toArray() + ['purpose' => $purpose, 'occasion' => $occasion, 'resend_of' => ''];
        $row = $this->table()->where($key)->first();

        $address = self::address($snapshot);

        if ($row !== null) {
            return $this->forgotten($row, $order, $snapshot, $address) ?? $this->again($row, $provider, $connectionId, $paidBy, $paid, $elsewhere);
        }

        $now = self::now();
        $set = $this->settings->of($order->environment, $purpose);
        $why = !$set['on'] ? BuyerMail::OFF : ($set['sender'] === null ? BuyerMail::NO_SENDER : $skip());
        $problem = $why === null && $set['sender'] === BuyerMail::SERVICE ? $this->problem($order->environment, $provider, $connectionId, $purpose) : null;
        $why ??= match (true) {
            $this->erased($order, $snapshot, $address) => BuyerMail::ERASED,
            $problem === null && $address === null => BuyerMail::NO_ADDRESS,
            default => null,
        };

        $outcome = match (true) {
            $why !== null => self::skipped($why),
            $problem !== null => ['status' => BuyerMail::FAILED, 'reason' => BuyerMail::SERVICE_CANNOT, 'error_code' => $problem, 'settled_ts' => $now],
            default => ['status' => BuyerMail::WAITING, 'reason' => $paidBy !== null && $paidBy > $now ? BuyerMail::AWAITS_PAYMENT : null] + $this->kept((string) $address),
        };
        // Whoever inserts first decided; the other takes that decision.
        $first = $this->table()->insertOrIgnore($outcome + $key + [
            'uuid' => (string) Str::uuid(), 'provider' => $provider, 'connection_id' => $connectionId, 'sender' => $set['on'] ? $set['sender'] : null,
            'setting_version' => $set['version'], 'happened_ts' => EventTime::seconds($happenedAt, EventTime::EARLIER), 'decided_ts' => $now,
            'due_ts' => max($now, $paidBy ?? $now), 'give_up_ts' => $giveUp, 'paid_ts' => $paid === true ? $now : null,
            'ordered_ts' => self::orderedAt($snapshot)?->getTimestamp(),
        ] + EventTime::zone($zone));
        $row = $this->table()->where($key)->first() ?? throw new BuyerMailException('The decision about the e-mail was not stored.');

        // Asked again after the write: an erasure that ended meanwhile did not see the row.
        return $this->forgotten($row, $order, $snapshot, $address)
            ?? ($first === 0 ? $this->again($row, $provider, $connectionId, $paidBy, $paid, $elsewhere) : BuyerMail::fromRow($row));
    }

    /** The e-mail given up because its buyer was erased; null when that is not so, or nothing is to be sent anyway. */
    private function forgotten(object $row, OrderIdentity $order, OrderSnapshot $snapshot, #[\SensitiveParameter] ?string $address): ?BuyerMail
    {
        $open = $row->status === BuyerMail::WAITING || ($row->status === BuyerMail::FAILED && $row->reason === BuyerMail::SERVICE_CANNOT);

        if (!$open || !$this->erased($order, $snapshot, $address)) {
            return null;
        }

        self::forget($this->db(), [$row->id]);

        return $this->find((string) $row->uuid);
    }

    /**
     * Whether the order was erased, or the address or the account that placed it since it was placed (Privacy\SubjectData).
     * A buyer who orders again after an erasure gets the e-mails about the new order.
     */
    private function erased(OrderIdentity $order, OrderSnapshot $snapshot, #[\SensitiveParameter] ?string $address): bool
    {
        $placed = self::orderedAt($snapshot);

        if ($this->erasures->isLocalErased($order->localType, $order->localId, $order->source)
            || ($address !== null && ($placed === null ? $this->erasures->isErased($address) : $this->erasures->isErasedSince($address, $placed)))) {
            return true;
        }

        // An erasure names the account of a customer by either type.
        foreach ($snapshot->customerId === null ? [] : ['customer', 'evo_user'] as $type) {
            if ($placed === null ? $this->erasures->isLocalErased($type, $snapshot->customerId, $order->source)
                : $this->erasures->isLocalErasedSince($type, $snapshot->customerId, $order->source, $placed)) {
                return true;
            }
        }

        return false;
    }

    /** When the order was placed; null when the shop does not say it in a way that can be read. */
    private static function orderedAt(OrderSnapshot $order): ?\DateTimeImmutable
    {
        return $order->createdAtKnown ? Timestamp::parse($order->createdAt) : null;
    }

    /** A later call about the same document or payment. */
    private function again(object $row, string $provider, string $connectionId, ?int $paidBy, ?bool $paid, bool $elsewhere): BuyerMail
    {
        $id = (string) $row->uuid;

        if ($paid === true || ($paid === null && $paidBy === null && $row->reason === BuyerMail::AWAITS_PAYMENT)) {
            $this->markPaid(array_intersect_key((array) $row, array_flip(['environment', 'source', 'local_type', 'local_id', 'purpose', 'occasion'])));
        }

        // Only this first one: a person who has it sent again knows that the buyer has it.
        if ($elsewhere) {
            $this->sentElsewhere($id);
        }

        // As it is after both.
        $row = $this->table()->where('uuid', $id)->first() ?? $row;

        if ($row->status === BuyerMail::WAITING && $row->reason === BuyerMail::AWAITS_PAYMENT && $paidBy === null) {
            $this->waiting($id)->where('reason', BuyerMail::AWAITS_PAYMENT)->update(['reason' => null, 'due_ts' => self::now()]);
        } elseif ($row->status === BuyerMail::FAILED && $row->reason === BuyerMail::SERVICE_CANNOT && (int) $row->give_up_ts > self::now()
            && $this->problem((string) $row->environment, $provider, $connectionId, (string) $row->purpose) === null) {
            // Nothing was sent. The plan was raised meanwhile, or it is another package's turn; claim() checks the rest.
            $this->table()->where('uuid', $id)->where('status', BuyerMail::FAILED)->where('reason', BuyerMail::SERVICE_CANNOT)->whereNull('resent_ts')->update(self::NO_PROPOSAL + [
                'status' => BuyerMail::WAITING, 'reason' => $paidBy !== null && $paidBy > self::now() ? BuyerMail::AWAITS_PAYMENT : null, 'error_code' => null, 'settled_ts' => null, 'provider' => $provider, 'connection_id' => $connectionId,
                'due_ts' => max(self::now(), $paidBy ?? 0),
            ]);
        }

        return $this->find($id) ?? BuyerMail::fromRow($row);
    }

    /**
     * Notes that a document is paid, also for the e-mails about it that were sent again, and closes those that would still ask for the money of a proforma.
     *
     * @param array<string, mixed> $about order, purpose and occasion
     */
    private function markPaid(array $about): void
    {
        $this->table()->where($about)->whereNull('paid_ts')->update(['paid_ts' => self::now()]);

        if ($about['purpose'] === BuyerMail::PROFORMA) {
            self::unsent($this->table()->where($about))->update(self::skipped(BuyerMail::PAID_ALREADY) + self::NO_PROPOSAL);
        }
    }

    /** Whether any e-mail about the proforma knows that it is paid: one sent again at that moment does not. */
    private function paidProforma(BuyerMail $mail): bool
    {
        return $mail->purpose === BuyerMail::PROFORMA
            && $this->table()->where($mail->order->toArray())->where('purpose', $mail->purpose)->where('occasion', $mail->occasion)->whereNotNull('paid_ts')->exists();
    }

    /**
     * Closes an e-mail nobody has begun to send. A claimed one only keeps the word, for refused(). Asked twice, as it may
     * be claimed or given back in between.
     */
    private function sentElsewhere(string $id): void
    {
        $close = fn (): bool => self::unsent($this->table()->where('uuid', $id)->whereNull('resent_ts'))->update(self::skipped(BuyerMail::SENT_ELSEWHERE) + self::NO_PROPOSAL) > 0;

        $close() || $this->table()->where('uuid', $id)->where('status', BuyerMail::SENDING)->update(['reason' => BuyerMail::SENT_ELSEWHERE]) > 0 || $close();
    }

    /** Those that wait, or would once their service can send. */
    private static function unsent(Builder $q): Builder
    {
        return $q->where(static fn (Builder $q) => $q->where('status', BuyerMail::WAITING)
            ->orWhere(static fn (Builder $q) => $q->where('status', BuyerMail::FAILED)->where('reason', BuyerMail::SERVICE_CANNOT)));
    }

    private function problem(string $environment, string $provider, string $connectionId, string $purpose): ?string
    {
        $sender = $this->senders->get($provider);
        $problem = $sender === null ? 'NOT_REGISTERED' : $sender->problem($environment, $connectionId, $purpose);

        return $problem === null ? null : self::code($problem);
    }

    /** Whether the service that issues for the order, or issued this document, keeps buyers from e-mails. */
    private function barred(OrderIdentity $order, ?string $provider): bool
    {
        foreach (array_unique(array_filter([$provider, $this->owner($order)])) as $issuer) {
            $registered = $this->registry->get($issuer);

            if ($registered instanceof DeclaresBuyerMail ? !$registered->mailsBuyer() : in_array($issuer, self::NOT_MAILED, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an invoice of the order is or will be e-mailed, also one that is recorded while its package has not asked
     * yet. That one is looked for first: once it is decided, the ledger has it.
     */
    private function invoiceCovers(OrderIdentity $order): bool
    {
        return $this->invoiceUndecided($order) || $this->invoiceMailed($order);
    }

    private function invoiceUndecided(OrderIdentity $order): bool
    {
        $set = $this->settings->of($order->environment, BuyerMail::INVOICE);

        if (!$set['on'] || $set['sender'] === null) {
            return false;
        }

        $since = self::now() - self::GIVE_UP_SECONDS;
        $open = [];

        foreach ($this->documents->forOrder($order->localId, $order->environment, $order->source, $order->localType) as $document) {
            $first = $document->linksOf(DocumentLink::ORDER)[0] ?? null;

            if ($document->kind === LegalDocument::INVOICE && $document->direction === LegalDocument::OUTBOUND && $document->status() === DocumentStatus::ISSUED && !self::gone($document)
                && [$first?->source, $first?->localType, $first?->id] === [$order->source, $order->localType, $order->localId]
                && EventTime::seconds(new \DateTimeImmutable($document->issuedAt ?? $document->createdAt), EventTime::LATER) > $since) {
                $open[] = $document->id;
            }
        }

        return $open !== [] && $this->table()->where($order->toArray())->where('purpose', BuyerMail::INVOICE)->whereIn('occasion', $open)->distinct()->count('occasion') < count($open);
    }

    private function invoiceMailed(OrderIdentity $order): bool
    {
        return $this->table()->where($order->toArray())->where('purpose', BuyerMail::INVOICE)->whereIn('status', self::LIVE)
            // One that ran out of time and that nobody looked at since is not sent any more.
            ->where(static fn (Builder $q) => $q->where('status', '!=', BuyerMail::WAITING)->orWhere('give_up_ts', '>', self::now()))->exists();
    }

    /** Whether an invoice of the order will be e-mailed. In doubt it will, so that the buyer does not get both. */
    private function invoiceExpected(OrderIdentity $order, ?bool $follows): bool
    {
        $set = $this->settings->of($order->environment, BuyerMail::INVOICE);

        if (!$set['on'] || $set['sender'] === null || $follows === false) {
            return false;
        }

        // One that was decided already is not e-mailed: invoiceMailed() said so.
        if ($follows === null && $this->table()->where($order->toArray())->where('purpose', BuyerMail::INVOICE)->exists()) {
            return false;
        }

        $owner = $this->owner($order);

        return $follows ?? ($owner === null ? $this->issuers->issuing($order->environment) !== [] : $owner !== IssuerDecision::NOBODY);
    }

    /** The service that issues the documents of the order; null while that is not decided. */
    private function owner(OrderIdentity $order): ?string
    {
        $assignment = $this->issuers->assignment($order);

        return $assignment?->state === IssuerAssignment::ASSIGNED ? $assignment->provider : null;
    }

    private static function gone(LegalDocument $document): bool
    {
        return $document->restrictedAt !== null || $document->status() === DocumentStatus::CANCELLED;
    }

    /** Whether the service was last seen to have it void or deleted. */
    private function seenGone(string $documentId): bool
    {
        foreach ($this->documents->observations($documentId) as $seen) {
            if ($seen->standing && in_array($seen->kind, [RecordedObservation::VOIDED, RecordedObservation::DELETED], true)) {
                return true;
            }
        }

        return false;
    }

    private static function isHistory(\DateTimeInterface $at): bool
    {
        return $at->getTimestamp() < self::now() - self::HISTORY_SECONDS;
    }

    /** The order's own address; null when no e-mail can go there. */
    private static function address(OrderSnapshot $order): ?string
    {
        $address = $order->customer?->email ?? $order->contact['email'] ?? null;
        $address = is_string($address) ? trim($address) : '';

        return strlen($address) <= 254 && filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $address : null;
    }

    /**
     * What is stored of the address of an e-mail that is to be sent. Without an erasure pepper nothing is: an erasure by
     * the address could not find it.
     *
     * @return array{address_masked: ?string, address_hash: ?string}
     */
    private function kept(#[\SensitiveParameter] string $address): array
    {
        try {
            return ['address_hash' => $this->erasures->hash(Erasures::normalize($address)), 'address_masked' => self::masked($address)];
        } catch (ErasurePepperException) {
            return ['address_hash' => null, 'address_masked' => null];
        }
    }

    /** @return array<string, mixed> the columns of an e-mail that is not sent; its address is not kept */
    private static function skipped(string $why): array
    {
        return ['status' => BuyerMail::SKIPPED, 'reason' => $why, 'settled_ts' => self::now(), 'address_masked' => null, 'address_hash' => null];
    }

    /** @param list<string> $from @param array<string, mixed> $set */
    private function report(string $id, string $token, array $from, array $set): ?BuyerMail
    {
        if ($this->installed()) {
            $this->claimed($id, $token, $from)->update($set + ['settled_ts' => self::now(), 'lease_until_ts' => null]);
        }

        return $this->find($id);
    }

    /** @param list<string> $in */
    private function claimed(string $id, string $token, array $in): Builder
    {
        return $this->table()->where('uuid', $id)->where('token', $token)->whereIn('status', $in);
    }

    private function waiting(string $id): Builder
    {
        return $this->table()->where('uuid', $id)->where('status', BuyerMail::WAITING);
    }

    private static function unrecorded(OrderIdentity $order, string $purpose, string $occasion, string $provider, string $connectionId, string $why): BuyerMail
    {
        return new BuyerMail('', $order, $purpose, $occasion, $provider, $connectionId, null, BuyerMail::SKIPPED, $why);
    }

    /** A code as stored: free text could hold an address. */
    private static function code(string $code): string
    {
        return preg_match('/^[A-Za-z0-9_.:\-]{1,64}$/D', $code) === 1 ? $code : 'UNREADABLE_CODE';
    }

    private static function now(): int
    {
        return Carbon::now()->getTimestamp();
    }

    private function outsideTransactions(): void
    {
        if ($this->db()->transactionLevel() > 0) {
            throw new BuyerMailException('Decide and claim e-mails to buyers outside database transactions, so that it is committed before anything is sent.');
        }
    }

    private function table(): Builder
    {
        return $this->db()->table(self::TABLE);
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
