<?php

namespace Elcreator\aFina\Addresses;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Security\SecretMask;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Orders that exist without the payer's complete address and wait for a person to write it: one row per order,
 * however it was made (the manager, an API, an import, a subscription period) and also when it is paid. Keeps the names
 * of the missing fields, never an address.
 */
final class AddressRequests
{
    private const TABLE = 'afina_order_addresses';

    public const OPEN = 'open';
    public const DONE = 'done';
    public const DISMISSED = 'dismissed';

    // What needed the address.
    public const ORDER = 'order';
    public const PAYMENT = 'payment';
    public const DOCUMENT = 'document';

    /** Closed by itself, because the order has its address. */
    public const SELF = 'afina';

    private bool $installed = false;

    public function __construct(private AddressRule $rule)
    {
    }

    /**
     * An order source reports an order it created or changed. Asks for the address of one made since the rule is on, and
     * closes the request once the address is there or the order is deleted. Older orders are asked about only when a
     * payment or a document needs them.
     */
    public function seen(OrderSnapshot $order, string $orderType = 'order'): void
    {
        $since = $this->rule->enforcedAt();

        if (!$this->installed()) {
            return;
        }

        $identity = OrderIdentity::of($order, $orderType);
        $missing = $order->deleted ? [] : AddressCheck::missing($order->billingAddress);

        if ($missing === []) {
            $this->close($identity, self::DONE, self::SELF);
        } elseif ($since !== null && Carbon::parse($order->createdAt)->greaterThanOrEqualTo($since->startOfSecond())) {
            $this->ask($identity, $missing, self::ORDER);
        }
    }

    /**
     * @param list<string> $missing fields of AddressCheck
     * @param string $cause ORDER, PAYMENT or DOCUMENT; only the last two open a dismissed request again
     */
    public function ask(OrderIdentity $order, array $missing, string $cause): void
    {
        if ($missing === [] || !$this->installed()) {
            return;
        }

        $now = Carbon::now();
        $values = ['state' => self::OPEN, 'missing' => implode(',', $missing), 'cause' => $cause, 'updated_at' => $now];

        if (DB::table(self::TABLE)->insertOrIgnore($values + $order->toArray() + ['id' => (string) Str::uuid(), 'asked_at' => $now, 'created_at' => $now]) === 1) {
            return;
        }

        $row = DB::table(self::TABLE)->where($order->toArray())->first();

        if ($row === null || ($row->state === self::DISMISSED && $cause === self::ORDER)) {
            return;
        }

        if ($row->state !== self::OPEN) {
            DB::table(self::TABLE)->where('id', $row->id)->where('state', $row->state)
                ->update($values + ['asked_at' => $now, 'closed_by' => null, 'closed_at' => null, 'reason' => null]);
        } elseif ($row->missing !== $values['missing'] || ($cause === self::DOCUMENT && $row->cause !== $cause)) {
            // A document that waits offers more decisions, so this cause stays once it is there.
            DB::table(self::TABLE)->where('id', $row->id)->where('state', self::OPEN)
                ->update(['missing' => $values['missing'], 'updated_at' => $now] + ($cause === self::DOCUMENT ? ['cause' => $cause] : []));
        }
    }

    /** An operator who completed the address is recorded also when the changed order closed the request first. */
    public function close(OrderIdentity $order, string $state, string $actor, string $reason = ''): void
    {
        if (!$this->installed()) {
            return;
        }

        DB::table(self::TABLE)->where($order->toArray())->where(static fn ($q) => $q->where('state', self::OPEN)
            ->when($actor !== self::SELF && $state === self::DONE, static fn ($q) => $q->orWhere(static fn ($q) => $q->where('state', self::DONE)->where('closed_by', self::SELF))))->update([
            'state' => $state, 'closed_by' => mb_strcut($actor, 0, 64), 'closed_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            'reason' => trim($reason) === '' ? null : SecretMask::redact(trim($reason), 500),
        ]);
    }

    /** Open requests; null before the migrations have run. */
    public function open(): ?Builder
    {
        return $this->installed() ? DB::table(self::TABLE)->where('state', self::OPEN) : null;
    }

    private function installed(): bool
    {
        return $this->installed = $this->installed || Schema::hasTable(self::TABLE);
    }
}
