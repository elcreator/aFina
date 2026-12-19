<?php

namespace Elcreator\aFina\Fx;

use Elcreator\aFina\Delivery\Subject;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentFee;
use Illuminate\Database\Connection as DbConnection;
use Illuminate\Support\Facades\DB;

/** Reads exchange-rate evidence. Every entry comes with its current revision, history() with all of them. */
final class FxQueries
{
    public const ENTRIES = 'afina_fx_entries';
    public const REVISIONS = 'afina_fx_revisions';
    public const REVIEWS = 'afina_fx_reviews';

    public function __construct(private ?string $connection = null)
    {
    }

    /** An entry by its id. */
    public function find(string $id): ?FxRecord
    {
        return $this->records(static fn ($q) => $q->where('uuid', $id))[0] ?? null;
    }

    /** An entry by what its package calls it (`connectionId` '' when none). */
    public function findByEvent(string $provider, string $connectionId, string $environment, string $purpose, string $eventKey): ?FxRecord
    {
        return $this->records(static fn ($q) => $q->where('provider', $provider)->where('connection_id', $connectionId)
            ->where('environment', $environment)->where('purpose', $purpose)->where('event_key', $eventKey))[0] ?? null;
    }

    /** @return list<FxRecord> the entries of an aFina document, oldest first */
    public function forDocument(string $documentId): array
    {
        return $this->records(static fn ($q) => $q->where('document_id', $documentId));
    }

    /** @return list<FxRecord> the entries of a payment in one environment, oldest first */
    public function forPayment(string $paymentId, string $environment): array
    {
        return $this->records(static fn ($q) => $q->where('payment_id', $paymentId)->where('environment', $environment));
    }

    /** @return list<FxRecord> what settled an entry, in the order it was linked */
    public function settling(string $id): array
    {
        $target = $this->head($id);

        return $target === null ? [] : $this->records(static fn ($q) => $q->where('settles_id', $target->id)->orderBy('settles_seq'));
    }

    /** @return list<FxRecord> every revision of an entry, oldest first: replaced, proposed and rejected ones too */
    public function history(string $id): array
    {
        $head = $this->head($id);

        if ($head === null) {
            return [];
        }

        return array_map(fn (object $row) => $this->hydrate($head, $row),
            $this->db()->table(self::REVISIONS)->where('entry_id', $head->id)->orderBy('revision')->get()->all());
    }

    /**
     * The realized difference of a payment or settlement, or the inputs for an ERP that calculates it.
     *
     * @return FxDifference|null null for an entry that settles nothing, or while a value is unknown
     */
    public function difference(string $id): ?FxDifference
    {
        $head = $this->head($id);
        $target = $head?->settles_id === null ? null : $this->db()->table(self::ENTRIES)->where('id', $head->settles_id)->first();

        return $target === null ? null : FxDifference::between($this->current($this->db(), $head), $this->current($this->db(), $target), self::before($this->db(), $head));
    }

    /**
     * What the parts linked before this one settled of its target, in minor units of the target's currency: money in
     * less money out, so below zero when more went out.
     *
     * @internal
     * @param bool $lock a locking read: within the registry's transaction an older snapshot could miss a sibling
     */
    public static function before(DbConnection $db, object $head, bool $lock = false): int
    {
        return (int) $db->table(self::ENTRIES)->where('settles_id', $head->settles_id)->where('settles_seq', '<', (int) $head->settles_seq)
            ->when($lock, static fn ($q) => $q->sharedLock())->pluck('applied_minor')->sum();
    }

    /**
     * @internal
     * @param bool $lock see before()
     */
    public function current(DbConnection $db, object $head, bool $lock = false): FxRecord
    {
        return $this->hydrate($head, $db->table(self::REVISIONS)->where('entry_id', $head->id)->where('revision', $head->current_revision)
            ->when($lock, static fn ($q) => $q->sharedLock())->first(), $db, $lock);
    }

    /** @internal */
    public function hydrate(object $head, object $row, ?DbConnection $db = null, bool $lock = false): FxRecord
    {
        $data = json_decode((string) $row->data, true, 16, JSON_THROW_ON_ERROR);
        $money = static fn (string $key): ?Money => isset($data[$key]) ? Money::fromArray($data[$key]) : null;
        $uuid = fn (?int $id): ?string => $id === null ? null : (string) ($db ?? $this->db())->table(self::ENTRIES)->where('id', $id)
            ->when($lock, static fn ($q) => $q->sharedLock())->value('uuid');
        $original = Money::fromArray($data['original']);
        $current = $row->status === FxRecord::CURRENT;

        return new FxRecord(
            (string) $head->uuid, (string) $head->provider, (string) $head->connection_id, (string) $head->environment, (string) $head->purpose,
            (string) $head->event_key, (int) $row->revision, (string) $row->status, (string) $row->origin,
            $original, (string) $data['currency'], $money('value'),
            isset($data['rate']) ? ExchangeRate::fromArray($data['rate']) : null,
            $data['rate_origin'] ?? null,
            ($data['rate_required'] ?? false) === true,
            $data['date'] ?? null,
            $uuid($head->settles_id === null ? null : (int) $head->settles_id),
            $money('applied') ?? $original,
            (string) ($data['direction'] ?? FxEntry::IN),
            $uuid($head->corrects_id === null ? null : (int) $head->corrects_id),
            isset($data['fees']) ? array_map(PaymentFee::fromArray(...), $data['fees']) : null,
            $money('rounding'), $money('net'), $money('difference'), $data['difference_by'] ?? null,
            $head->document_id, $head->payment_id,
            $head->orders === null ? [] : Subject::list(json_decode((string) $head->orders, true, 8, JSON_THROW_ON_ERROR)),
            $current ? $head->review_code : null,
            $current ? $head->decision : null,
            $row->actor, $row->reason,
        );
    }

    /**
     * @param \Closure(\Illuminate\Database\Query\Builder): mixed $scope
     * @return list<FxRecord>
     */
    private function records(\Closure $scope): array
    {
        $query = $this->db()->table(self::ENTRIES)->whereNotNull('current_revision');
        $scope($query);

        return array_map(fn (object $head) => $this->current($this->db(), $head), $query->orderBy('id')->get()->all());
    }

    private function head(string $id): ?object
    {
        return $this->db()->table(self::ENTRIES)->where('uuid', $id)->whereNotNull('current_revision')->first();
    }

    private function db(): DbConnection
    {
        return DB::connection($this->connection);
    }
}
