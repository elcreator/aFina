<?php

namespace Elcreator\aFina\Finance\External;

use Carbon\Carbon;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Finance\FinanceException;
use Illuminate\Support\Facades\DB;

/**
 * Where money that crosses between aFina and an accounting service came from, so that neither side sends it back:
 *
 * - A package that exports a payment (or refund) records the attempt before it calls the service (exporting()), then
 *   the service's id (exported()) or that nothing was made (failed()). The adoption of the service's money refuses
 *   one aFina exported and holds one that may be an export whose outcome is not known yet.
 * - A payment aFina adopted from a service is recorded here by ExternalMoneyLedger. An exporter asks mayExport()
 *   before sending a captured payment to its connection.
 */
final class ExternalOrigins
{
    public const TABLE = 'afina_finance_external_origins';
    public const ALLOCATIONS = 'afina_finance_external_origin_allocations';
    public const MAX_ALLOCATIONS = 100;

    public const AFINA = 'afina';
    public const EXTERNAL = 'external';

    public const ATTEMPT = 'attempt';
    public const CONFIRMED = 'confirmed';
    public const FAILED = 'failed';

    /**
     * Records that aFina is about to export a local movement to a connection; call it before calling the service.
     * Repeats are no-ops while the outcome is open; a retry of a failed attempt opens it again, a confirmed one stays.
     * A payment the service applies to several invoices names each part: a list of OriginAllocation instead of the
     * order and amount (a list of one is the same as the order and amount). Each part holds money of the service for
     * its order while the outcome is open; a retry of a failed attempt replaces the list.
     *
     * @param string $organization the service's organization or company it goes to, as ExternalMovement names it; '' when it has none
     * @param string $localKind such as `payment` or `refund`
     * @param string $localRef aFina's id of it, such as the payment uuid
     * @param string $remoteKind the kind it becomes in the service, as ExternalMovement names it (`payment`)
     * @param OrderIdentity|list<OriginAllocation> $order the order it pays, or its parts
     * @param Money|null $money what it pays the order; null with a list
     *
     * @throws FinanceException also before the origins table exists: the service's copy of an export without an origin could be adopted as new money
     */
    public function exporting(string $environment, string $connectionId, string $organization, string $localKind, string $localRef, string $remoteKind,
        OrderIdentity|array $order, ?Money $money = null): void
    {
        $this->check($organization, $localKind, $localRef, $remoteKind);
        $allocations = self::allocations($order, $money);
        $listed = DB::connection()->getSchemaBuilder()->hasTable(self::ALLOCATIONS);

        // Parts after the first would hold no money while the outcome is open, and adopting them would count them twice.
        if (count($allocations) > 1 && !$listed) {
            throw new FinanceException('An export to several orders needs the allocations table; run the aFina migrations first.');
        }

        $this->assertInstalled();

        // One transaction: an attempt open with only some of its parts would hold too little money, and a repeat never heals it.
        DB::transaction(function () use ($environment, $connectionId, $organization, $localKind, $localRef, $remoteKind, $allocations, $listed) {
            $now = Carbon::now();
            $first = $allocations[0];
            $attempt = ['state' => self::ATTEMPT, 'organization' => $organization, 'remote_kind' => $remoteKind, 'commerce_source' => $first->order->source,
                'order_local_type' => $first->order->localType, 'order_local_id' => $first->order->localId, 'currency' => $first->money->currency,
                'amount_minor' => $first->money->amount_minor, 'updated_at' => $now];
            $local = $this->local($environment, $connectionId, self::AFINA, $localKind, $localRef);
            $opened = DB::table(self::TABLE)->where($local)->where('state', self::FAILED)->update($attempt) > 0
                || DB::table(self::TABLE)->insertOrIgnore($local + $attempt + ['remote_id' => '', 'created_at' => $now]) > 0;

            if ($opened && $listed) {
                $id = DB::table(self::TABLE)->where($local)->value('id');
                DB::table(self::ALLOCATIONS)->where('origin_id', $id)->delete();

                // One allocation stays on the origin row alone, as before the list.
                if (count($allocations) > 1) {
                    DB::table(self::ALLOCATIONS)->insert(array_map(static fn (OriginAllocation $a, int $i) => ['origin_id' => $id, 'seq' => $i + 1,
                        'commerce_source' => $a->order->source, 'order_local_type' => $a->order->localType, 'order_local_id' => $a->order->localId,
                        'currency' => $a->money->currency, 'amount_minor' => $a->money->amount_minor, 'created_at' => $now], $allocations, array_keys($allocations)));
                }
            }
        });
    }

    /**
     * @param OrderIdentity|list<OriginAllocation> $order
     *
     * @return non-empty-list<OriginAllocation>
     */
    private static function allocations(OrderIdentity|array $order, ?Money $money): array
    {
        if ($order instanceof OrderIdentity) {
            return $money !== null ? [new OriginAllocation($order, $money)] : throw new FinanceException('An export of one order names its amount.');
        }

        $ok = $money === null && $order !== [] && count($order) <= self::MAX_ALLOCATIONS && array_is_list($order);

        foreach ($order as $allocation) {
            $ok = $ok && $allocation instanceof OriginAllocation;
        }

        return $ok ? $order : throw new FinanceException('An export names 1 to ' . self::MAX_ALLOCATIONS . ' allocations, each an order and its amount, and no other amount.');
    }
    /**
     * The service made it with this id in this organization: its money is aFina's own from now on and never adopted back.
     *
     * @throws FinanceException also before the origins table exists; call it again once the migrations ran
     */
    public function exported(string $environment, string $connectionId, string $organization, string $localKind, string $localRef, string $remoteKind, string $remoteId): void
    {
        $this->check($organization, $localKind, $localRef, $remoteKind);

        if ($remoteId === '' || strlen($remoteId) > 191) {
            throw new FinanceException('An exported movement names the remote id the service gave it, 1 to 191 bytes.');
        }

        $this->assertInstalled();

        $now = Carbon::now();
        $confirmed = ['state' => self::CONFIRMED, 'organization' => $organization, 'remote_kind' => $remoteKind, 'remote_id' => $remoteId, 'updated_at' => $now];
        $local = $this->local($environment, $connectionId, self::AFINA, $localKind, $localRef);

        // Without an attempt recorded before (a package that did not call exporting()), the export is recorded as made.
        if (DB::table(self::TABLE)->where($local)->update($confirmed) === 0) {
            DB::table(self::TABLE)->insertOrIgnore($local + $confirmed + ['created_at' => $now]);
        }
    }

    /** The service made nothing for this attempt (it refused, or a read showed it absent). Without the origins table there is no attempt to end. */
    public function failed(string $environment, string $connectionId, string $localKind, string $localRef): void
    {
        if (!$this->installed()) {
            return;
        }

        DB::table(self::TABLE)->where($this->local($environment, $connectionId, self::AFINA, $localKind, $localRef))->where('state', self::ATTEMPT)
            ->update(['state' => self::FAILED, 'updated_at' => Carbon::now()]);
    }

    /** Whether aFina exported this remote movement to the organization of the connection; another organization may use the same ids. */
    public function isOwnExport(string $environment, string $connectionId, string $organization, string $remoteKind, string $remoteId): bool
    {
        return $this->installed() && DB::table(self::TABLE)->where('environment', $environment)->where('connection_id', $connectionId)->where('organization', $organization)
            ->where('remote_kind', $remoteKind)->where('remote_id', $remoteId)->where('origin', self::AFINA)->where('state', self::CONFIRMED)->exists();
    }

    /**
     * Exports to the organization of the connection whose outcome is still open for one of these orders, in this currency and amount.
     *
     * @param list<OrderIdentity> $orders
     */
    public function openAttempt(string $environment, string $connectionId, string $organization, string $remoteKind, array $orders, Money $money): bool
    {
        if ($orders === [] || !$this->installed()) {
            return false;
        }

        $open = static fn ($q) => $q->where('environment', $environment)->where('connection_id', $connectionId)->where('organization', $organization)
            ->where('origin', self::AFINA)->where('state', self::ATTEMPT)->where('remote_kind', $remoteKind);
        $part = static fn ($q) => $q->where('currency', $money->currency)->where('amount_minor', $money->amount_minor)->where(static function ($q) use ($orders) {
            foreach ($orders as $order) {
                $q->orWhere(static fn ($o) => $o->where('commerce_source', $order->source)->where('order_local_type', $order->localType)->where('order_local_id', $order->localId));
            }
        });

        if ($part($open(DB::table(self::TABLE)))->exists()) {
            return true;
        }

        return DB::connection()->getSchemaBuilder()->hasTable(self::ALLOCATIONS)
            && $part(DB::table(self::ALLOCATIONS)->whereIn('origin_id', static fn ($q) => $open($q->select('id')->from(self::TABLE))))->exists();
    }

    /**
     * The payments of accounting services a Finance payment stands for: the one it was adopted from as new money, the one a
     * person linked it to (ExternalMoneyLedger::SAME) or a package did (the same reference, adoptExisting()). A list,
     * as one payment, such as a receipt of the shop, can stand for one in each of several connections; which of them is
     * meant is for the caller to say. It still names the origin of a payment taken out of Finance since.
     *
     * Empty for a payment that came from no service, also for one aFina exported there itself: that copy is aFina's own
     * money (exportedTo(), isOwnExport()). Without the table of the origins the ledger answers, without that of the ledger
     * the origins do, then with no allocation. It reads only and takes no lock.
     *
     * @param string $paymentId the uuid of the Finance payment
     *
     * @return list<RemotePayment>
     */
    public function remotesOf(string $paymentId): array
    {
        $remotes = $named = [];

        if ($paymentId === '') {
            return [];
        }

        $schema = DB::connection()->getSchemaBuilder();

        if ($schema->hasTable(ExternalMoneyLedger::TABLE)) {
            // A movement that holds a payment counts for its order, and only the order has an index.
            $payment = $schema->hasTable('afina_payments') ? DB::table('afina_payments')->where('uuid', $paymentId)
                ->first(['environment', 'commerce_source', 'order_local_type', 'order_local_id']) : null;
            $rows = DB::table(ExternalMoneyLedger::TABLE)->where('payment_uuid', $paymentId)
                ->when(($payment->order_local_id ?? null) !== null, static fn ($q) => $q->where('environment', $payment->environment)
                    ->where('commerce_source', $payment->commerce_source)->where('order_local_type', $payment->order_local_type)->where('order_local_id', $payment->order_local_id))
                ->orderBy('id')->get(['environment', 'connection_id', 'organization', 'kind', 'remote_id', 'allocation_id']);

            foreach ($rows as $row) {
                $remotes[] = $remote = new RemotePayment((string) $row->environment, (string) $row->connection_id, (string) $row->organization, (string) $row->kind,
                    (string) $row->remote_id, (string) $row->allocation_id);
                $named[] = [$remote->environment, $remote->connectionId, $remote->organization, $remote->kind, $remote->remoteId];
            }
        }

        if ($this->installed()) {
            $rows = DB::table(self::TABLE)->where('local_kind', 'payment')->where('local_ref', $paymentId)->where('origin', self::EXTERNAL)
                ->orderBy('id')->get(['environment', 'connection_id', 'organization', 'remote_kind', 'remote_id']);

            foreach ($rows as $row) {
                $name = [(string) $row->environment, (string) $row->connection_id, (string) $row->organization, (string) $row->remote_kind, (string) $row->remote_id];

                if (!in_array($name, $named, true)) {
                    $remotes[] = new RemotePayment(...$name);
                }
            }
        }

        return $remotes;
    }

    /** The connection a Finance payment was adopted from, any one of several (remotesOf() names all); null when aFina did not adopt it. */
    public function adoptedFrom(string $paymentId): ?string
    {
        if (!$this->installed()) {
            return null;
        }

        $id = DB::table(self::TABLE)->where('origin', self::EXTERNAL)->where('local_kind', 'payment')->where('local_ref', $paymentId)->value('connection_id');

        return $id === null ? null : (string) $id;
    }

    /** False when the payment came from this connection: sending it there again would count it twice. */
    public function mayExport(string $connectionId, string $paymentId): bool
    {
        return !$this->installed() || !DB::table(self::TABLE)->where('origin', self::EXTERNAL)->where('local_kind', 'payment')->where('local_ref', $paymentId)
            ->where('connection_id', $connectionId)->exists();
    }

    /** Whether aFina exported the payment to the connection, or tried to and the outcome is not known. */
    public function exportedTo(string $connectionId, string $paymentId): bool
    {
        return $this->installed() && DB::table(self::TABLE)->where('origin', self::AFINA)->where('local_kind', 'payment')->where('local_ref', $paymentId)
            ->where('connection_id', $connectionId)->where('state', '!=', self::FAILED)->exists();
    }

    /**
     * Whether the payment crossed to or from the connection, or an export of it may have: one whose outcome is open counts,
     * one that failed does not. It knows the payment's own ref only, not refs a package makes for parts of it.
     */
    public function crossed(string $connectionId, string $paymentId): bool
    {
        return $this->installed() && DB::table(self::TABLE)->where('local_kind', 'payment')->where('local_ref', $paymentId)
            ->where('connection_id', $connectionId)->where('state', '!=', self::FAILED)->exists();
    }

    /** @internal ExternalMoneyLedger records an adopted payment inside its transaction. */
    public function adopted(string $environment, string $connectionId, string $organization, string $paymentId, string $remoteKind, string $remoteId, OrderIdentity $order, Money $money): void
    {
        // Thrown inside the ledger's transaction: an adoption without its origin could be exported back and count twice.
        if (!$this->installed()) {
            throw new FinanceException('An adopted payment needs the external origins table; run the aFina migrations first.');
        }

        $now = Carbon::now();
        DB::table(self::TABLE)->insertOrIgnore([
            'environment' => $environment, 'connection_id' => $connectionId, 'organization' => $organization, 'origin' => self::EXTERNAL, 'state' => self::CONFIRMED,
            'local_kind' => 'payment', 'local_ref' => $paymentId, 'remote_kind' => $remoteKind, 'remote_id' => $remoteId,
            'commerce_source' => $order->source, 'order_local_type' => $order->localType, 'order_local_id' => $order->localId,
            'currency' => $money->currency, 'amount_minor' => $money->amount_minor, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** @return array<string, string> */
    private function local(string $environment, string $connectionId, string $origin, string $localKind, string $localRef): array
    {
        return ['environment' => $environment, 'connection_id' => $connectionId, 'origin' => $origin, 'local_kind' => $localKind, 'local_ref' => $localRef];
    }

    private function check(string $organization, string $localKind, string $localRef, string $remoteKind): void
    {
        if (strlen($organization) > 191) {
            throw new FinanceException('An origin names the service\'s organization in at most 191 bytes.');
        }

        foreach ([$localKind, $remoteKind] as $kind) {
            if (preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $kind) !== 1) {
                throw new FinanceException('An origin kind is 2 to 32 lowercase letters, digits and underscores.');
            }
        }

        if ($localRef === '' || strlen($localRef) > 191) {
            throw new FinanceException('An origin names aFina\'s id of the movement, 1 to 191 bytes.');
        }
    }

    private function assertInstalled(): void
    {
        if (!$this->installed()) {
            throw new FinanceException('An export needs the external origins table; run the aFina migrations first.');
        }
    }

    private function installed(): bool
    {
        return DB::connection()->getSchemaBuilder()->hasTable(self::TABLE);
    }
}
