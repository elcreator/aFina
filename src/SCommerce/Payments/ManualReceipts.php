<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Carbon\Carbon;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Elcreator\aFina\Support\BusinessZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Seiger\sCommerce\Events\EventScope;
use Seiger\sCommerce\Payment\LedgerEntry;
use Seiger\sCommerce\Payment\PaymentFlow;
use Seiger\sCommerce\Payment\PaymentSchedule;
use Seiger\sCommerce\Payment\PaymentSummary;

/**
 * Money a manager received by another method than the order has, e.g. cash for an order to be paid by
 * transfer. It becomes a row of the sCommerce ledger, which ShopPayments reports with the chosen method.
 */
final class ManualReceipts
{
    /** Ledger metadata naming how the money was paid; ShopPayments takes it before anything it would guess. */
    public const METHOD = 'method_code';

    public const MAX_NOTE = 255;

    /** Extra methods when the site's own `scommerce` settings do not name any. */
    public const EXTRA = ['cash', 'card', 'cheque'];

    private const CODE = '/\A[a-z0-9][a-z0-9_.-]{0,31}\z/';

    /**
     * @param list<string>|array<string, string> $extra methods the shop has no row for: codes, or code => label
     * @param (\Closure(string): ?string)|null $label the text of a code in the manager's language
     */
    public function __construct(
        private SCommerceAdapter $adapter,
        private ProviderRegistry $providers,
        private array $extra = [],
        private ?\Closure $label = null,
    ) {
    }

    /**
     * The methods to choose from: the shop's active ones and the order's own first, then the extra ones.
     * aFina's methods and internal sources such as gift cards record their money themselves.
     *
     * @return array<string, array{label: string, provider: string}> by method code
     */
    public function methods(Model $order, string $locale = 'en'): array
    {
        $own = self::orderMethod($order);
        $methods = [];
        $names = [];

        foreach (DB::table('s_payment_methods')->orderBy('position')->orderBy('id')->get(['name', 'identifier', 'title', 'active']) as $row) {
            $key = $row->name . $row->identifier;
            $provider = strtolower(trim((string) $row->name));

            if ((!$row->active && $key !== $own) || $row->name === CheckoutPayments::NAME || $this->providers->hasInternalSource($provider)
                || strlen($key) > 64 || preg_match(self::CODE, $provider) !== 1) {
                continue;
            }

            $names[$provider] = true;
            $entry = [$key => ['label' => self::title($row->title, $locale) ?? $key, 'provider' => $provider]];
            $methods = $key === $own ? $entry + $methods : $methods + $entry;
        }

        foreach ($this->extra as $code => $label) {
            [$code, $label] = is_int($code) ? [strtolower(trim((string) $label)), null] : [strtolower(trim($code)), trim((string) $label)];

            if (preg_match(self::CODE, $code) === 1 && !isset($methods[$code]) && !isset($names[$code]) && !$this->providers->hasInternalSource($code)) {
                $methods[$code] = ['label' => $label !== null && $label !== '' ? $label : (($this->label)?->__invoke($code) ?? ucfirst(str_replace(['_', '-', '.'], ' ', $code))), 'provider' => $code];
            }
        }

        // Two methods may have the same title; the code tells them apart.
        $labels = array_count_values(array_column($methods, 'label'));

        foreach ($methods as $code => $method) {
            if ($labels[$method['label']] > 1) {
                $methods[$code]['label'] .= " ({$code})";
            }
        }

        return $methods;
    }

    /**
     * What the form on the order page starts with; null when there is nothing to record.
     *
     * @return array{order: int, amount: string, currency: string, methods: array<string, string>, nonce: string, today: string}|null
     */
    public function form(object $order, string $locale): ?array
    {
        if (!$order instanceof Model || !$order->exists || !(new PaymentFlow())->ledgerAvailable() || ($due = $this->outstanding($order)) <= 0) {
            return null;
        }

        $methods = array_map(static fn (array $method) => $method['label'], $this->methods($order, $locale));

        return $methods === [] ? null : [
            'order' => (int) $order->getKey(),
            'amount' => PaymentSummary::decimal($due),
            'currency' => strtoupper((string) $order->getAttribute('currency')),
            'methods' => $methods,
            'nonce' => bin2hex(random_bytes(16)),
            'today' => BusinessZone::current()->dayOf(Carbon::now()),
        ];
    }

    /** What is left to receive, in hundredths as the ledger counts: the balance sCommerce would collect less payments in progress. */
    public function outstanding(Model $order): int
    {
        $summary = (new PaymentFlow())->summary($order);

        // sCommerce after 1.4.2 takes no more money for a cancelled, returned or deleted order; 1.4.2 has no such rule.
        if (is_callable([$summary, 'receivableMinor'])) {
            return $summary->receivableMinor();
        }

        return max(0, $summary->outstandingMinor() - $summary->authorizedMinor - $summary->pendingMinor);
    }

    /**
     * @param string $amount decimal, at most the outstanding amount
     * @param string $nonce of the form: sending the form again records nothing more
     * @param string $paidOn YYYY-MM-DD the money was received; '' for today
     * @param string $reference the bank statement line, terminal receipt or cash slip number; '' when there is none
     * @return array{payment: int, created: bool}
     * @throws ManualReceiptException
     */
    public function record(int $orderId, string $amount, string $method, string $note, string $nonce, int $managerId, string $paidOn = '', string $reference = ''): array
    {
        $amount = str_replace(',', '.', trim($amount));
        $minor = preg_match('/\A\d{1,10}(?:\.\d{1,2})?\z/', $amount) === 1 ? PaymentFlow::toMinor($amount) : 0;

        if ($minor <= 0) {
            throw new ManualReceiptException(ManualReceiptException::AMOUNT);
        }

        if (preg_match('/\A[0-9a-f]{32}\z/', $nonce) !== 1) {
            throw new ManualReceiptException(ManualReceiptException::FORM);
        }

        $books = BusinessZone::current();
        $zone = $books->zone;
        $paidOn = trim($paidOn) === '' ? $books->dayOf(Carbon::now()) : trim($paidOn);
        $reference = trim($reference);

        if (!ManualMoney::validDate($paidOn, $zone)) {
            throw new ManualReceiptException(ManualReceiptException::DATE);
        }

        if (!ManualMoney::validRef($reference)) {
            throw new ManualReceiptException(ManualReceiptException::REFERENCE);
        }

        $details = [ManualMoney::PAID_ON => $paidOn] + ($reference === '' ? [] : [ManualMoney::TRANSACTION_REF => $reference]);
        $write = fn (): array => DB::transaction(function () use ($orderId, $minor, $method, $note, $nonce, $details, $zone, $managerId): array {
            // The lock PaymentFlow takes too: two managers cannot receive the same balance twice.
            /** @var Model $order */
            $order = $this->adapter->orders()->whereKey($orderId)->lockForUpdate()->first() ?? throw new ManualReceiptException(ManualReceiptException::ORDER);
            $flow = new PaymentFlow();
            $reference = "receive/{$orderId}/" . substr(hash('sha256', $nonce), 0, 24);
            // By the form alone: after a lost answer the manager may send it again with another method.
            $existing = DB::table('s_order_payments')->where('order_id', $orderId)->where('provider_ref', $reference)->first();

            if ($existing !== null) {
                $stored = OrderMapper::json($existing->metadata);

                // A row of an older form has no day: only what it stored is compared.
                if (PaymentFlow::toMinor($existing->amount) !== $minor || ($stored[self::METHOD] ?? null) !== $method
                    || (isset($stored[ManualMoney::PAID_ON]) && $stored[ManualMoney::PAID_ON] !== $details[ManualMoney::PAID_ON])
                    || ($stored[ManualMoney::TRANSACTION_REF] ?? null) !== ($details[ManualMoney::TRANSACTION_REF] ?? null)) {
                    throw new ManualReceiptException(ManualReceiptException::REPEATED);
                }

                return ['payment' => (int) $existing->id, 'created' => false];
            }

            $chosen = $this->methods($order)[$method] ?? throw new ManualReceiptException(ManualReceiptException::METHOD);

            if ($minor > $this->outstanding($order)) {
                throw new ManualReceiptException(ManualReceiptException::TOO_MUCH);
            }

            $summary = $flow->summary($order);
            $next = PaymentSchedule::nextPayment($order, $summary);
            $kind = $next !== null && $next['kind'] === 'deposit' && $minor <= $next['amountMinor'] ? 'deposit' : 'final';
            $note = mb_substr(trim($note), 0, self::MAX_NOTE);
            $result = $flow->record($order, new LedgerEntry($kind, 'captured', $minor / 100, $summary->currency, $chosen['provider'], $reference, null,
                [self::METHOD => $method] + ($note === '' ? [] : ['note' => $note]) + $details + [ManualMoney::PAID_ON_ZONE => $zone, ManualMoney::RECORDED_BY => $managerId], null,
                ...LedgerMethods::named($method)));

            return ['payment' => (int) $result->payment->id, 'created' => $result->created];
        });

        return class_exists(EventScope::class) ? EventScope::run('manager_payment_action', $managerId, $write) : $write();
    }

    /** The checkout key of the order's method. */
    private static function orderMethod(Model $order): string
    {
        return trim((string) (OrderMapper::json($order->getAttributes()['payment_info'] ?? null)['method'] ?? ''));
    }

    private static function title(mixed $stored, string $locale): ?string
    {
        $titles = array_filter(OrderMapper::json($stored), static fn ($title) => is_string($title) && trim($title) !== '');
        $title = $titles[$locale] ?? $titles['en'] ?? (reset($titles) ?: null);

        return $title === null ? null : trim(strip_tags($title));
    }
}
