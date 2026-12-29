<?php

namespace Elcreator\aFina\BuyerMail;

use Carbon\Carbon;
use Elcreator\aFina\Privacy\ErasurePepper;
use Elcreator\aFina\Privacy\ErasurePepperException;
use Elcreator\aFina\Privacy\Erasures;
use Elcreator\aFina\Support\EventTime;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * Sends the e-mails other packages wrote, with the site's mail settings, and keeps a record of each attempt. It decides
 * nothing: no setting, earlier e-mail, erasure or missing table keeps one from being sent, and the record never changes
 * the answer. Whether an e-mail is sent, and again, is up to the package. The ones aFina decides about are in {@see BuyerMails}.
 */
final class PackageMails
{
    public const TABLE = 'afina_package_mails';

    private const SAVEPOINT = 'afina_package_mail';

    /** How long after the erasure of an order finishErasures() looks for what it left, and how long before it that may have been recorded. */
    private const ERASURE_LOOK_BACK_SECONDS = 7 * 86400;
    private const ERASURE_OPEN_SECONDS = 86400;
    /** How long after it: an hour of a clock change included. */
    private const ERASURE_AFTER_SECONDS = 2 * 3600;

    public function __construct(
        private SiteHtmlMail $mail,
        private LoggerInterface $log,
        private Erasures $erasures = new Erasures(),
        private ?string $connection = null,
    ) {
    }

    /**
     * Sends the e-mail now, once. Never throws. May be called inside a database transaction; its record is then rolled
     * back with it, the e-mail is not.
     *
     * @return MailOutcome status BuyerMail::SENT; FAILED: nothing was sent, `retry` tells whether the cause may pass;
     *         UNCONFIRMED: it may have been sent, and you decide whether to send it again
     */
    public function send(#[\SensitiveParameter] PackageMail $mail): MailOutcome
    {
        $recipient = trim($mail->recipient);

        try {
            $outcome = match (true) {
                !Erasures::isEmail($recipient) => MailOutcome::refused('ADDRESS_NOT_SUPPORTED'),
                trim($mail->html) === '' => MailOutcome::refused('NO_TEXT'),
                default => $this->mail->send($recipient, $mail->subject, $mail->html),
            };
        } catch (\Throwable $e) {
            $this->warn('aFina could not tell how an e-mail of a package ended.', $mail, $e);
            $outcome = MailOutcome::unknown('SENDMAIL_EXCEPTION');
        }

        $this->record($mail, $recipient, $outcome);

        return $outcome;
    }

    /**
     * Removes a person's address from the records of all packages. For a package that erases somebody by itself, such as the
     * recipient of a gift; the erasure of aFina (Privacy\SubjectData) does it already. Marks nobody as erased, so an e-mail
     * sent there later is recorded with its address again.
     *
     * @return int records changed
     * @throws ErasurePepperException when records have addresses and the key to find one in them cannot be read; nothing was removed
     */
    public function forget(#[\SensitiveParameter] string $address): int
    {
        if (!$this->installed()) {
            return 0;
        }

        try {
            $hash = $this->erasures->hash(Erasures::normalize($address));
        } catch (ErasurePepperException $e) {
            return !ErasurePepper::isConfigured() && $this->table()->whereNotNull('address_hash')->doesntExist() ? 0 : throw $e;
        }

        return self::clear($this->db(), $this->table()->where('address_hash', $hash)->pluck('id')->all());
    }

    /**
     * Removes the addresses from these records.
     *
     * @internal for an erasure (Privacy\SubjectData)
     * @param list<int|string> $ids row ids: by the key only, so no gap is locked in which a package inserts
     */
    public static function clear(DbConnection $db, array $ids): int
    {
        $changed = 0;

        foreach (array_chunk($ids, 500) as $chunk) {
            $changed += $db->table(self::TABLE)->whereIn('id', $chunk)->update(['address_masked' => null, 'address_hash' => null]);
        }

        return $changed;
    }

    /**
     * Clears what an erasure could not see: a record written in a transaction that was open meanwhile, whose process ended
     * right after its commit. Run every minute.
     *
     * @internal
     */
    public function finishErasures(): void
    {
        if (!$this->installed()) {
            return;
        }

        // By the address whenever it was recorded: the transaction may have been open for any time.
        self::clear($this->db(), $this->table()->whereIn('address_hash', $this->db()->table('afina_erasure_marks')->select('identifier_hash')->where('keyed', true))->pluck('id')->all());

        // An order is no plain hash to compare with, so only records near an erasure are looked at.
        $since = Carbon::now()->subSeconds(self::ERASURE_LOOK_BACK_SECONDS);

        foreach ($this->db()->table('afina_erasures')->where('created_at', '>=', $since)->pluck('created_at') as $at) {
            $at = Carbon::parse($at)->getTimestamp();
            $this->clearErased($this->table()->whereNotNull('address_hash')->whereNotNull('local_id')
                ->whereBetween('recorded_ts', [$at - self::ERASURE_OPEN_SECONDS, $at + self::ERASURE_AFTER_SECONDS]));
        }
    }

    public function installed(): bool
    {
        return $this->db()->getSchemaBuilder()->hasTable(self::TABLE);
    }

    private function record(#[\SensitiveParameter] PackageMail $mail, #[\SensitiveParameter] string $recipient, MailOutcome $outcome): void
    {
        $inside = false;

        try {
            $db = $this->db();
            $inside = $db->transactionLevel() > 0;
            // A failed statement ends the caller's transaction on PostgreSQL. A nested transaction() is no help: it leaves the
            // savepoint as it is after a deadlock.
            $inside && $db->unprepared('SAVEPOINT ' . self::SAVEPOINT);
            $address = $this->kept($mail, $recipient);
            $id = $this->table()->insertGetId([
                'package' => $mail->package, 'kind' => $mail->kind, 'audience' => $mail->audience, 'environment' => $mail->environment,
                'source' => $mail->order?->source, 'local_type' => $mail->order?->localType, 'local_id' => $mail->order?->localId,
                'reference' => $mail->keptReference(), 'outcome' => $outcome->status, 'error_code' => $outcome->code === '' ? null : $outcome->code,
                'recorded_ts' => Carbon::now()->getTimestamp(),
            ] + $address + EventTime::zone());
            $inside && $db->unprepared('RELEASE SAVEPOINT ' . self::SAVEPOINT);
        } catch (\Throwable $e) {
            try {
                $inside && $this->db()->unprepared('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
            } catch (\Throwable) {
                // The transaction itself is gone; its owner learns that from the commit.
            }

            $this->warn('aFina could not record an e-mail of a package.', $mail, $e);

            return;
        }

        if ($address['address_hash'] === null) {
            return;
        }

        // Asked again once the record is visible: an erasure that ended meanwhile did not see it.
        $again = function () use ($id, $mail): void {
            try {
                $this->clearErased($this->table()->where('id', $id));
            } catch (\Throwable $e) {
                $this->warn('aFina could not check the record of an e-mail against the erasures.', $mail, $e);
            }
        };

        try {
            $inside ? $db->afterCommit($again) : $again();
        } catch (\RuntimeException) {
            // A connection without a transactions manager: finishErasures() looks.
        }
    }

    /**
     * What is stored of the address: nothing for one that was erased, or without an erasure pepper, as no erasure could find it.
     *
     * @return array{address_masked: ?string, address_hash: ?string}
     */
    private function kept(#[\SensitiveParameter] PackageMail $mail, #[\SensitiveParameter] string $recipient): array
    {
        $none = ['address_masked' => null, 'address_hash' => null];

        try {
            if (!Erasures::isEmail($recipient) || $this->erasures->isErased($recipient)
                || ($mail->order !== null && $this->erasures->isLocalErased($mail->order->localType, $mail->order->localId, $mail->order->source))) {
                return $none;
            }

            return ['address_masked' => BuyerMails::masked($recipient), 'address_hash' => $this->erasures->hash(Erasures::normalize($recipient))];
        } catch (ErasurePepperException) {
            return $none;
        }
    }

    /** Clears those of the records whose address or order was erased. */
    private function clearErased(Builder $records): void
    {
        $rows = $records->whereNotNull('address_hash')->get(['id', 'address_hash', 'source', 'local_type', 'local_id']);

        $erased = $rows->filter(function (object $r): bool {
            try {
                return $this->erasures->isHashErased((string) $r->address_hash)
                    || ($r->local_id !== null && $this->erasures->isLocalErased((string) $r->local_type, (string) $r->local_id, (string) $r->source));
            } catch (ErasurePepperException) {
                return false; // finishErasures() looks again.
            }
        });

        self::clear($this->db(), $erased->pluck('id')->all());
    }

    /** Never the message of the exception: it may have the address. */
    private function warn(string $message, #[\SensitiveParameter] PackageMail $mail, \Throwable $e): void
    {
        try {
            $this->log->warning($message, ['package' => $mail->package, 'kind' => $mail->kind, 'exception' => $e::class]);
        } catch (\Throwable) {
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
