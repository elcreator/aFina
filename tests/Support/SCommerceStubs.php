<?php

/**
 * Minimal stand-ins for the sCommerce 1.4.2 payment API the aFina bridge uses, so the bridge
 * runs without sCommerce installed. Signatures and observable behaviour follow sCommerce
 * (ledger idempotency by provider and reference, allowed transitions, currency and environment
 * checks, payment status projection, installment requests); storage is simplified.
 *
 * Deliberately absent: `Seiger\sCommerce\Models\sOrder` and the `sCommerce` facade, whose
 * presence is the service provider's capability guard. Orders use the injected test model.
 */

namespace Seiger\sCommerce\Interfaces {
    interface PaymentMethodInterface
    {
        public function getId(): int;

        public function getIdentifier(): string;

        public function getName(): string;

        public function getType(): string;

        public function getTitle(?string $lang = null): string;

        public function getDescription(?string $lang = null): string;

        public function isActive(): bool;

        public function payButton(int|string|array $data): string;

        public function validatePayment(array $data): bool;

        public function processPayment(array $data): array|bool;

        public function initializeCredentials(): self;

        public function getSettings(): array;

        public function defineSettings(): array;

        public function defineCredentials(): array;

        public function prepareSettings(array $data): string;

        public function getMode(): string;

        public function defineAvailableModes(): array;
    }

    interface InstallmentPaymentMethodInterface extends PaymentMethodInterface
    {
    }
}

namespace Seiger\sCommerce\Models {
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Support\Str;

    class sPaymentMethod extends Model
    {
        protected $table = 's_payment_methods';
        protected $fillable = ['name', 'class', 'identifier', 'active', 'position', 'title', 'description'];

        protected static function booted(): void
        {
            static::creating(static function ($model) {
                $model->uuid = $model->uuid ?: (string) Str::uuid();
            });
        }

        public function scopeActive($query)
        {
            return $query->where('active', true);
        }
    }

    class sOrderPayment extends Model
    {
        protected $table = 's_order_payments';
    }
}

namespace Seiger\sCommerce\Payment {
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Support\Facades\DB;
    use Seiger\sCommerce\Interfaces\InstallmentPaymentMethodInterface;
    use Seiger\sCommerce\Interfaces\PaymentMethodInterface;
    use Seiger\sCommerce\Models\sPaymentMethod;

    abstract class BasePaymentMethod implements PaymentMethodInterface
    {
        protected sPaymentMethod $method;
        public $credentials = [];
        public $settings = [];

        public function __construct(string $identifier = '')
        {
            $this->method = sPaymentMethod::where('name', $this->getName())->where('identifier', $identifier)->first()
                ?? new sPaymentMethod(['name' => $this->getName(), 'class' => static::class, 'identifier' => $identifier]);
            $this->initializeCredentials();
        }

        public function getId(): int
        {
            return (int) $this->method->id;
        }

        public function getIdentifier(): string
        {
            return $this->getName() . $this->method->identifier;
        }

        public function getTitle(?string $lang = null): string
        {
            return $this->localized((string) ($this->method->title ?? ''), $lang);
        }

        public function getDescription(?string $lang = null): string
        {
            return $this->localized((string) ($this->method->description ?? ''), $lang);
        }

        public function getSettings(): array
        {
            $settings = json_decode($this->method->settings ?? '', true);

            return $this->settings = is_array($settings) ? $settings : [];
        }

        public function getMode(): string
        {
            return $this->method->mode ?? '';
        }

        public function isActive(): bool
        {
            return (bool) $this->method->active;
        }

        public function defineAvailableModes(): array
        {
            return [];
        }

        public function initializeCredentials(): self
        {
            return $this;
        }

        public function prepareSettings(array $data): string
        {
            $names = [];

            foreach ($this->defineSettings() as $group) {
                foreach ($group['fields'] ?? [] as $field) {
                    $names[] = $field['name'];
                }
            }

            return json_encode(array_intersect_key($data, array_flip($names)));
        }

        private function localized(string $json, ?string $lang): string
        {
            $data = json_decode($json, true);

            return is_array($data) ? (string) ($data[$lang ?? 'en'] ?? ($data['en'] ?? reset($data))) : '';
        }
    }

    // AFINA_TEST_SCOMMERCE=1.4 declares the API of sCommerce 1.4.2; otherwise the one after it.
    define('AFINA_STUB_SCOMMERCE_OLD', getenv('AFINA_TEST_SCOMMERCE') === '1.4');

    // The new API first: PHPStan reads the first declaration.
    if (!AFINA_STUB_SCOMMERCE_OLD) {
        final readonly class LedgerEntry
        {
            public function __construct(
                public string $kind,
                public string $status,
                public float $amount,
                public string $currency,
                public string $provider,
                public ?string $providerRef = null,
                public ?string $parentProviderRef = null,
                public array $metadata = [],
                public ?\DateTimeImmutable $occurredAt = null,
                public ?string $methodKey = null,
                public ?int $methodId = null,
            ) {
            }
        }

        trait PaymentSummaryCollection
        {
            public function collectibleMinor(): int
            {
                return $this->collectionAllowed ? $this->outstandingMinor() : 0;
            }

            public function receivableMinor(): int
            {
                return max(0, $this->collectibleMinor() - $this->authorizedMinor - $this->pendingMinor);
            }
        }
    } else {
        final readonly class LedgerEntry
        {
            public function __construct(
                public string $kind,
                public string $status,
                public float $amount,
                public string $currency,
                public string $provider,
                public ?string $providerRef = null,
                public ?string $parentProviderRef = null,
                public array $metadata = [],
                public ?\DateTimeImmutable $occurredAt = null,
            ) {
            }
        }
    }

    if (!trait_exists(PaymentSummaryCollection::class, false)) {
        trait PaymentSummaryCollection
        {
        }
    }

    final class PaymentMethodResolver
    {
        public static function forKey(string $key): ?PaymentMethodInterface
        {
            $rows = sPaymentMethod::query()->get()->filter(static fn ($row) => $row->name . $row->identifier === $key);
            $class = (string) ($rows->first()->class ?? '');

            return $rows->count() === 1 && class_exists($class) ? new $class((string) $rows->first()->identifier) : null;
        }

        /** By the binding of the row, else by the only method row with the provider's name. */
        public static function forPayment(object $payment): ?PaymentMethodInterface
        {
            $bound = (json_decode((string) $payment->metadata, true) ?: [])['_ledger'] ?? [];

            if (isset($bound['method_key'])) {
                $method = self::forKey($bound['method_key']);

                return $method?->getId() === $bound['method_id'] ? $method : null;
            }

            $rows = sPaymentMethod::query()->get()->filter(static fn ($row) => strtolower((string) $row->name) === $payment->provider);

            return $rows->count() === 1 ? self::forKey($rows->first()->name . $rows->first()->identifier) : null;
        }
    }

    final readonly class LedgerResult
    {
        public function __construct(public object $payment, public bool $created, public bool $changed, public ?string $previousStatus)
        {
        }
    }

    final class LedgerConflictException extends \RuntimeException
    {
    }

    final readonly class PaymentSummary
    {
        use PaymentSummaryCollection;

        public function __construct(
            public string $currency,
            public int $totalMinor,
            public int $capturedMinor,
            public int $authorizedMinor,
            public int $pendingMinor,
            public int $status,
            public ?array $nextInstallment,
            public int $refundedMinor = 0,
            public bool $collectionAllowed = true,
        ) {
        }

        public function netMinor(): int
        {
            return max(0, $this->capturedMinor - $this->refundedMinor);
        }

        public function outstandingMinor(): int
        {
            return max(0, $this->totalMinor - $this->netMinor());
        }

        public function overpaidMinor(): int
        {
            return max(0, $this->netMinor() - $this->totalMinor);
        }

        public function allocatedMinor(): int
        {
            return $this->capturedMinor + $this->authorizedMinor + $this->pendingMinor;
        }

        public static function decimal(int $minor): string
        {
            return intdiv($minor, 100) . '.' . str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
        }
    }

    class PaymentFlow
    {
        private const FAILURES = ['failed', 'rejected', 'expired', 'canceled'];
        private const RECEIVED = ['captured', 'disputed', 'refunded', 'partially_refunded'];
        private const REFUNDS = ['refunded', 'partially_refunded'];

        public function ledgerAvailable(): bool
        {
            return true;
        }

        public function record(Model $order, LedgerEntry $entry): LedgerResult
        {
            $currency = strtoupper(trim($entry->currency)) ?: strtoupper((string) $order->currency);

            if (self::toMinor($entry->amount) <= 0 || !in_array($entry->kind, ['deposit', 'final', 'manual', 'refund'], true)) {
                throw new \InvalidArgumentException('Ledger amount must be a positive amount with at most two decimals.');
            }

            if ($currency !== strtoupper((string) $order->currency)) {
                throw new \InvalidArgumentException("Ledger currency {$currency} differs from the order currency.");
            }

            $environment = $entry->metadata['environment'] ?? null;

            if ($environment !== null && $environment !== self::environmentOf($order)) {
                throw new \InvalidArgumentException('Ledger environment differs from the order environment.');
            }

            if (!preg_match('/\A[a-z0-9][a-z0-9_.:-]{0,31}\z/', $entry->provider)) {
                throw new \InvalidArgumentException('Provider must be a lowercase key of at most 32 characters.');
            }

            return DB::transaction(function () use ($order, $entry, $currency): LedgerResult {
                $existing = $entry->providerRef === null ? null : $this->findByProviderRef($entry->provider, $entry->providerRef);

                if ($existing !== null) {
                    $parent = (json_decode((string) $existing->metadata, true) ?: [])['_ledger']['parent_provider_ref'] ?? null;

                    if ((int) $existing->order_id !== (int) $order->getKey() || $existing->kind !== $entry->kind
                        || self::toMinor((string) $existing->amount) !== self::toMinor($entry->amount) || $existing->currency !== $currency
                        || ($entry->parentProviderRef !== null && $parent !== $entry->parentProviderRef)) {
                        throw new LedgerConflictException("Provider reference {$entry->provider}/{$entry->providerRef} was recorded with a different kind, amount, currency or parent.");
                    }

                    if (($binding = self::binding($entry, $existing)) !== null) {
                        $stored = json_decode((string) $existing->metadata, true) ?: [];
                        $stored['_ledger'] = $binding + ($stored['_ledger'] ?? []);
                        DB::table('s_order_payments')->where('id', $existing->id)->update(['metadata' => json_encode($stored)]);
                    }

                    return $this->apply($order, $existing, $entry->status, $entry->metadata);
                }

                if ($entry->parentProviderRef !== null) {
                    $parent = $this->findByProviderRef($entry->provider, $entry->parentProviderRef)
                        ?? throw new \InvalidArgumentException("Unknown parent payment {$entry->provider}/{$entry->parentProviderRef}.");

                    if ((int) $parent->order_id !== (int) $order->getKey() || $parent->kind === 'refund') {
                        throw new LedgerConflictException('Parent payment belongs to another order or kind.');
                    }
                }

                $metadata = $entry->metadata;
                unset($metadata['_ledger']);
                $context = ($entry->parentProviderRef === null ? [] : ['parent_provider_ref' => $entry->parentProviderRef])
                    + (self::binding($entry, isset($parent) ? $parent : null) ?? []);
                if ($context !== []) {
                    $metadata['_ledger'] = $context;
                }
                $id = DB::table('s_order_payments')->insertGetId([
                    'order_id' => $order->getKey(),
                    'sequence' => (int) DB::table('s_order_payments')->where('order_id', $order->getKey())->max('sequence') + 1,
                    'kind' => $entry->kind,
                    'status' => $entry->status,
                    'amount' => sprintf('%.2F', self::toMinor($entry->amount) / 100),
                    'currency' => $currency,
                    'provider' => $entry->provider,
                    'provider_ref' => $entry->providerRef,
                    'metadata' => json_encode($metadata),
                    'captured_at' => $entry->status === 'captured' ? ($entry->occurredAt ?? new \DateTimeImmutable())->format('Y-m-d H:i:s') : null,
                ]);
                $this->sync($order);

                return new LedgerResult(DB::table('s_order_payments')->find($id), true, true, null);
            });
        }

        public function recordRefunded(Model $o, float $amount, string $currency, string $provider, string $refundRef, ?string $parentProviderRef = null, array $metadata = []): LedgerResult
        {
            return $this->record($o, new LedgerEntry('refund', 'refunded', $amount, $currency, $provider, $refundRef, $parentProviderRef, $metadata));
        }

        public function recordCanceled(Model $order, string $provider, string $providerRef, array $metadata = []): LedgerResult
        {
            $existing = $this->findByProviderRef($provider, $providerRef) ?? throw new \OutOfBoundsException('No ledger entry.');

            return $this->apply($order, $existing, 'canceled', $metadata);
        }

        public function findByProviderRef(string $provider, string $providerRef): ?object
        {
            return DB::table('s_order_payments')->where('provider', $provider)->where('provider_ref', $providerRef)->first();
        }

        public function summary(Model $order): PaymentSummary
        {
            $captured = $refunded = $authorized = $pending = 0;
            $last = null;

            foreach (DB::table('s_order_payments')->where('order_id', $order->getKey())->orderBy('sequence')->get() as $row) {
                $amount = self::toMinor((string) $row->amount);

                if ($row->kind === 'refund') {
                    $refunded += in_array($row->status, self::REFUNDS, true) ? $amount : 0;
                    $last = $row->status;
                    continue;
                }

                $captured += in_array($row->status, self::RECEIVED, true) ? $amount : 0;
                $authorized += $row->status === 'authorized' ? $amount : 0;
                $pending += $row->status === 'pending' ? $amount : 0;
                $last = $row->status;
            }

            $total = self::toMinor((string) $order->cost);
            $net = max(0, $captured - $refunded);
            $status = match (true) {
                $captured > 0 && $refunded > 0 && $net <= 0 => 6,
                $captured > 0 && $refunded > 0 && $net < $total => 7,
                $net >= $total && $total > 0 => 3,
                $net > 0 => 2,
                $last === 'pending' => 1,
                $last === 'canceled' => 9,
                default => 0,
            };
            $schedule = PaymentSchedule::of($order);

            return new PaymentSummary(strtoupper((string) $order->currency), $total, $captured, $authorized, $pending, $status,
                $schedule ? PaymentSchedule::next($schedule, $captured + $authorized + $pending, max(0, $total - $net), $total) : null, $refunded,
                !in_array((int) $order->status, [0, 9, 12], true) && $order->deleted_at === null);
        }

        public static function toMinor(mixed $amount): int
        {
            return is_numeric($amount) ? (int) round((float) $amount * 100) : 0;
        }

        /** As sCommerce after 1.4.2: kept from the row or its parent, never replaced, and only a method it knows. */
        private static function binding(LedgerEntry $entry, ?object $prior): ?array
        {
            $bound = array_intersect_key((json_decode((string) $prior?->metadata, true) ?: [])['_ledger'] ?? [], ['method_key' => 1, 'method_id' => 1]);

            if (($entry->methodKey ?? null) === null) {
                return $bound ?: null;
            }

            if ($bound !== []) {
                return $bound === ['method_key' => $entry->methodKey, 'method_id' => $entry->methodId] ? $bound
                    : throw new LedgerConflictException('A payment method binding cannot be replaced.');
            }

            return PaymentMethodResolver::forKey($entry->methodKey)?->getId() === $entry->methodId
                ? ['method_key' => $entry->methodKey, 'method_id' => $entry->methodId]
                : throw new \InvalidArgumentException('Configured payment method key/id is missing or ambiguous.');
        }

        private function apply(Model $order, object $row, string $status, array $metadata): LedgerResult
        {
            $from = (string) $row->status;
            $allowed = $row->kind === 'refund' ? $from === 'pending' && in_array($status, [...self::REFUNDS, ...self::FAILURES], true) : match (true) {
                $from === 'pending' => in_array($status, ['authorized', 'captured', ...self::FAILURES], true),
                $from === 'authorized' => in_array($status, ['captured', ...self::FAILURES], true),
                $from === 'captured' => $status === 'disputed',
                in_array($from, self::FAILURES, true) => $status === 'captured',
                default => false,
            };

            if ($from === $status || !$allowed) {
                return new LedgerResult($row, false, false, $from);
            }

            $stored = json_decode((string) $row->metadata, true) ?: [];
            DB::table('s_order_payments')->where('id', $row->id)->update(['status' => $status, 'metadata' => json_encode(array_replace($metadata, $stored))]);
            $this->sync($order);

            return new LedgerResult(DB::table('s_order_payments')->find($row->id), false, true, $from);
        }

        /** Through the model, as sCommerce does, so order observers see the change. */
        private function sync(Model $order): void
        {
            $order->payment_status = $this->summary($order)->status;
            $order->save();
        }

        private static function environmentOf(Model $order): string
        {
            $meta = $order->getAttributes()['meta'] ?? null;
            $meta = is_string($meta) ? json_decode($meta, true) : $meta;
            $context = is_array($meta) ? ($meta['integration'] ?? null) : null;

            return !is_array($context) || ($context['environment'] ?? null) === 'live' ? 'live' : 'test';
        }
    }

    final class PaymentSchedule
    {
        public static function of(Model|array $order): array
        {
            $info = $order instanceof Model ? $order->getAttributes()['payment_info'] ?? null : ($order['payment_info'] ?? null);
            $info = is_string($info) ? json_decode($info, true) : $info;

            return is_array($info['schedule'] ?? null) ? $info['schedule'] : [];
        }

        public static function next(array $schedule, int $allocatedMinor, int $balanceDueMinor, ?int $totalMinor = null): ?array
        {
            if ($balanceDueMinor <= 0) {
                return null;
            }

            $schedule = array_values($schedule);
            $earlier = 0;

            foreach ($schedule as $index => $item) {
                $itemMinor = PaymentFlow::toMinor((string) ($item['amount'] ?? 0));

                if ($totalMinor !== null && $index === count($schedule) - 1) {
                    $itemMinor = max(0, $totalMinor - $earlier);
                }

                $earlier += $itemMinor;
                $covered = min($itemMinor, max(0, $allocatedMinor));
                $allocatedMinor -= $covered;

                if ($covered < $itemMinor) {
                    $amountMinor = min($itemMinor - $covered, $balanceDueMinor);

                    return ['id' => (string) ($item['id'] ?? ''), 'kind' => (string) ($item['kind'] ?? 'final'), 'amount' => round($amountMinor / 100, 2),
                        'amountMinor' => $amountMinor, 'due' => (string) ($item['due'] ?? 'checkout')];
                }
            }

            return null;
        }

        public static function nextPayment(Model $order, PaymentSummary $summary): ?array
        {
            if (self::of($order)) {
                return $summary->nextInstallment;
            }

            return self::next([['id' => '1', 'kind' => 'final', 'amount' => 0, 'due' => 'manual']], $summary->allocatedMinor(), $summary->outstandingMinor(), $summary->totalMinor);
        }

        public static function isDue(array $installment, Model $order): bool
        {
            $due = (string) ($installment['due'] ?? 'checkout');

            return str_starts_with($due, 'on_status:') ? (int) $order->status === (int) substr($due, 10) : in_array($due, ['checkout', 'manual'], true);
        }

        public static function paymentRequest(Model $order, array $installment): array
        {
            $amountMinor = (int) ($installment['amountMinor'] ?? PaymentFlow::toMinor((string) $installment['amount']));

            return [
                'kind' => (string) $installment['kind'],
                'amount' => round($amountMinor / 100, 2),
                'currency' => strtoupper((string) $order->currency),
                'orderIdentifier' => (string) $order->identifier,
                'scheduleItem' => (string) $installment['id'],
                'key' => "installment/{$order->getKey()}/{$installment['id']}/{$amountMinor}",
            ];
        }

        public static function supports(?PaymentMethodInterface $method): bool
        {
            return $method instanceof InstallmentPaymentMethodInterface;
        }
    }
}

namespace Seiger\sCommerce\Interfaces {
    use Seiger\sCommerce\Payment\PaymentOperationRequest;
    use Seiger\sCommerce\Payment\PaymentOperationResult;

    interface DelegatedPaymentOperationsInterface extends PaymentMethodInterface
    {
        public function supportsPaymentOperation(string $action): bool;

        public function runPaymentOperation(PaymentOperationRequest $request): PaymentOperationResult;
    }

    if (!AFINA_STUB_SCOMMERCE_OLD) {
        interface PaymentRefundReservationInterface
        {
            public function reservedRefundMinor(\Seiger\sCommerce\Models\sOrderPayment $payment, ?string $exceptKey = null): int;
        }
    }
}

namespace Seiger\sCommerce\Payment {
    use Illuminate\Database\Eloquent\Model;

    final readonly class PaymentOperationRequest
    {
        public function __construct(
            public string $action,
            public Model $order,
            public Model $payment,
            public ?float $amount,
            public string $currency,
            public string $reason,
            public string $idempotencyKey,
            public int $actorId,
        ) {
        }
    }

    final readonly class PaymentOperationResult
    {
        public const SUCCEEDED = 'succeeded';
        public const PENDING = 'pending';
        public const FAILED = 'failed';

        public function __construct(
            public string $outcome,
            public ?string $providerRef = null,
            public string $message = '',
            public array $metadata = [],
        ) {
        }
    }
}
