<?php

namespace Elcreator\aFina\SCommerce\Payments;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Finance\Contracts\NeedsPayerContact;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\PayerContact;
use Elcreator\aFina\Finance\Data\ProviderManifest;
use Elcreator\aFina\Finance\Payments\AddressRequiredException;
use Elcreator\aFina\Finance\Payments\PaymentInitiation;
use Elcreator\aFina\Finance\Payments\PaymentInitiator;
use Elcreator\aFina\Finance\Payments\PaymentStatus;
use Elcreator\aFina\Finance\Payments\TooManyAttemptsException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Hooks\SoftEvents;
use Elcreator\aFina\SCommerce\OrderMapper;
use Elcreator\aFina\SCommerce\SCommerceAdapter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Seiger\sCommerce\Payment\PaymentFlow;
use Seiger\sCommerce\Payment\PaymentSchedule;

/**
 * What an aFina payment method row of sCommerce does: availability, the server-side
 * payment request and opening the payment through Finance.
 *
 * A row's identifier is `_<connection public id>_<method code>`. The connection named there
 * fixes the provider and account; the order's stored checkout environment picks the
 * connection of that provider that is used (a test order only ever a test connection).
 *
 * `pay()` fires `afina.PaymentAttemptRefused` when the method cannot be used (method_unavailable)
 * or nothing is due (nothing_due); availability checks for rendering never do.
 */
final class CheckoutPayments
{
    public const NAME = 'afina';
    public const ORDER_TYPE = 'order';

    public const UNAVAILABLE = 'AFINA_METHOD_UNAVAILABLE';
    public const ORDER_NOT_FOUND = 'AFINA_ORDER_NOT_FOUND';
    public const NOTHING_DUE = 'AFINA_NOTHING_DUE';
    public const REQUEST_INVALID = 'AFINA_PAYMENT_REQUEST_INVALID';
    public const TEST_REFUSED = 'AFINA_TEST_CONTEXT_REFUSED';
    public const FAILED = 'AFINA_PAYMENT_FAILED';
    public const DECLINED = 'AFINA_PAYMENT_DECLINED';
    public const CURRENCY_UNSUPPORTED = 'AFINA_CURRENCY_NOT_SUPPORTED';
    public const TOO_MANY_ATTEMPTS = TooManyAttemptsException::CODE;

    public const ADDRESS_REQUIRED = AddressRequiredException::CODE;

    private const KINDS = ['deposit', 'final'];

    public function __construct(
        private SCommerceAdapter $adapter,
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private PaymentInitiator $initiator,
        private LoggerInterface $logger,
        private ?ReturnUrls $returnUrls = null,
        /** @var (\Closure(): ?string)|null the storefront's current currency */
        private ?\Closure $currentCurrency = null,
    ) {
    }

    public static function identifier(string $publicId, string $methodCode): string
    {
        return '_' . $publicId . '_' . $methodCode;
    }

    /** @return array{0: string, 1: string}|null public id and method code */
    public static function parse(string $identifier): ?array
    {
        return preg_match('/^_([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})_([a-z][a-z0-9_]{0,31})$/D', $identifier, $m) ? [$m[1], $m[2]] : null;
    }

    /**
     * Whether the row may be offered and paid with, and why not. The admin switch is the row's
     * `active`; the rest comes from the aFina connection and its provider. With a currency, a
     * method the provider declares only for other currencies is `currency_not_supported`.
     *
     * @return array{available: bool, reason: string, connection: ?Connection, manifest: ?ProviderManifest, method: string}
     */
    public function availability(bool $active, string $identifier, ?string $currency = null): array
    {
        $out = ['available' => false, 'reason' => '', 'connection' => null, 'manifest' => null, 'method' => ''];
        $parsed = self::parse($identifier);

        if (!$active) {
            return ['reason' => 'method_disabled'] + $out;
        }

        if ($parsed === null) {
            return ['reason' => 'invalid_identifier'] + $out;
        }

        $out['method'] = $parsed[1];

        try {
            $connection = $this->connections->getByPublicId($parsed[0]);
        } catch (ConnectionException) {
            return ['reason' => 'connection_missing'] + $out;
        }

        $out['connection'] = $connection;
        // Rows come from live connections; test orders switch to the provider's test connection.
        $reason = $connection->environment() === 'live' ? $this->usable($connection) : 'connection_not_live';

        if ($reason !== null) {
            return ['reason' => $reason] + $out;
        }

        $manifest = $this->providers->manifest($connection->provider());
        $out['manifest'] = $manifest;

        if ($manifest->paymentMethods !== [] && !in_array($parsed[1], $manifest->paymentMethods, true)) {
            return ['reason' => 'method_not_offered'] + $out;
        }

        if ($currency !== null && $currency !== '' && !$manifest->supportsCurrency($parsed[1], strtoupper($currency))) {
            return ['reason' => 'currency_not_supported'] + $out;
        }

        return ['available' => true] + $out;
    }

    /** The storefront's current currency, or null when it cannot be told (no sCommerce facade, console). */
    public function currentCurrency(): ?string
    {
        try {
            $currency = $this->currentCurrency === null ? null : ($this->currentCurrency)();
        } catch (\Throwable) {
            return null;
        }

        return is_string($currency) && $currency !== '' ? strtoupper($currency) : null;
    }

    /**
     * `processPayment()`: the amount and kind come only from the server-side payment request,
     * never from client fields. Never throws; a refusal is `success: false` with a code.
     *
     * @param array<string, mixed> $data what sCommerce passes (order attributes, `payment_request`, `checkout_context`)
     * @return array{success: bool, redirectTo?: string, afina_payment_id?: string, message?: string, error_code?: string}
     */
    public function pay(bool $active, string $identifier, array $data): array
    {
        try {
            return $this->attempt($active, $identifier, $data);
        } catch (\Throwable $e) {
            $this->logger->warning('aFina could not open a sCommerce payment.', ['exception' => $e::class]);

            return self::refusal(self::FAILED, 'scommerce_payment_failed');
        }
    }

    private function attempt(bool $active, string $identifier, array $data): array
    {
        $availability = $this->availability($active, $identifier);

        if (!$availability['available']) {
            SoftEvents::paymentAttemptRefused('method_unavailable', null, $availability['method']);

            return self::refusal(self::UNAVAILABLE, 'scommerce_payment_unavailable');
        }

        $order = $this->order($data);

        if ($order === null) {
            return self::refusal(self::ORDER_NOT_FOUND, 'scommerce_order_not_found');
        }

        if ($this->availability($active, $identifier, (string) $order->getAttribute('currency'))['reason'] === 'currency_not_supported') {
            SoftEvents::paymentAttemptRefused('method_unavailable', (string) $order->getKey(), $availability['method']);

            return self::refusal(self::CURRENCY_UNSUPPORTED, 'scommerce_currency_not_supported');
        }

        $request = $this->request($order, $data);

        if ($request === self::NOTHING_DUE) {
            SoftEvents::paymentAttemptRefused('nothing_due', (string) $order->getKey(), $availability['method']);

            return self::refusal(self::NOTHING_DUE, 'scommerce_nothing_due');
        }

        if (is_string($request)) {
            return self::refusal(self::REQUEST_INVALID, 'scommerce_payment_request_invalid');
        }

        [$environment, $actorId] = self::context($order);

        // sCommerce refuses test checkouts for guests; a stored one is not trusted either.
        if ($environment === 'test' && $actorId < 1) {
            return self::refusal(self::TEST_REFUSED, 'scommerce_test_refused');
        }

        $connection = $this->forEnvironment($availability['connection'], $environment);

        if ($connection === null) {
            $this->logger->warning('aFina: no usable payment connection for this order environment.', [
                'provider' => $availability['connection']->provider(), 'environment' => $environment]);

            // Only a test order gets here: a live one's connection is the live, usable row availability() returned.
            return self::refusal(self::TEST_REFUSED, 'scommerce_test_refused');
        }

        try {
            $money = SCommerceLedger::money($request['amount'], $request['currency']);
            // Its captures must fit the ledger.
            SCommerceLedger::provider($connection->provider(), $environment);
            $initiated = $this->initiator->initiate(new PaymentInitiation(
                new ExecutionContext($environment, $connection->id(), $connection->accountKey(), (string) Str::uuid(), $actorId > 0 ? 'evo-web-user:' . $actorId : null),
                $money,
                OrderMapper::SOURCE,
                self::ORDER_TYPE,
                (string) $order->getKey(),
                // Same order, installment, method and amount: the same payment. Another method or total: a new one.
                sprintf('%s:%s:%s:%s:%s%s:%d:%s', OrderMapper::SOURCE, $order->getKey(), $request['kind'], $request['scheduleItem'],
                    self::NAME, $identifier, $money->amount_minor, $money->currency),
                $request['kind'],
                $availability['method'],
                ['order_ref' => self::opaqueRef($order)] + ($this->returnUrls?->for((string) $order->getAttribute('identifier')) ?? []),
                $this->payer($connection->provider(), (string) $order->getKey(), $availability['method']),
                // Another shop may be the site's order source.
                fn () => $this->adapter->get((string) $order->getKey())->billingAddress,
            ));
        } catch (AddressRequiredException) {
            return self::refusal(self::ADDRESS_REQUIRED, 'scommerce_address_required');
        } catch (TooManyAttemptsException) {
            return self::refusal(self::TOO_MANY_ATTEMPTS, 'scommerce_too_many_attempts');
        } catch (\Throwable $e) {
            $this->logger->warning('aFina could not open a sCommerce payment.', ['order' => (string) $order->getKey(), 'exception' => $e::class]);

            return self::refusal(self::FAILED, 'scommerce_payment_failed');
        }

        if ($initiated->status === PaymentStatus::FAILED) {
            return self::refusal(self::DECLINED, 'scommerce_payment_declined');
        }

        // Unknown: the next attempt with the same intent lets the provider's recovery find the payment.
        if (!$initiated->operation->succeeded()) {
            return self::refusal(self::FAILED, 'scommerce_payment_failed');
        }

        $out = ['success' => true, 'afina_payment_id' => $initiated->paymentId];
        $redirect = $initiated->result?->redirectUrl;

        return $redirect !== null && $redirect !== '' ? $out + ['redirectTo' => $redirect] : $out;
    }

    /** The buyer's contact from the order snapshot, read only for a provider that asks for it (privacy.md). */
    private function payer(string $provider, string $orderId, string $method): ?PayerContact
    {
        $instance = $this->providers->provider($provider);

        if (!$instance instanceof NeedsPayerContact || $instance->payerContactFields($method) === []) {
            return null;
        }

        $customer = $this->adapter->get($orderId)->customer;

        return $customer === null ? null : new PayerContact($customer->email, $customer->name, $customer->phone);
    }

    /**
     * What a pay button shows: the order identifier and the server-side request; null when
     * the method is unavailable, nothing is due or the pay link would refuse the method.
     *
     * @param string|null $key the method's checkout key; null: not compared with the order's own
     * @return array{identifier: string, kind: string, amount: string, currency: string}|null
     */
    public function button(bool $active, string $identifier, int|string|array $data, ?string $key = null): ?array
    {
        if (!$this->availability($active, $identifier)['available']) {
            return null;
        }

        $order = is_int($data)
            ? self::open($this->adapter->orders()->whereKey($data)->first())
            : $this->order(is_array($data) ? $data : ['identifier' => $data]);

        if ($order !== null && !$this->availability($active, $identifier, (string) $order->getAttribute('currency'))['available']) {
            return null;
        }

        if ($order !== null && $key !== null && !self::payLinkTakes($order, $key)) {
            return null;
        }

        $request = $order === null ? null : $this->request($order, is_array($data) ? $data : []);

        if (!is_array($request)) {
            return null;
        }

        return ['identifier' => (string) $order->getAttribute('identifier'), 'kind' => $request['kind'],
            'amount' => SCommerceLedger::money($request['amount'], $request['currency'])->toDecimalString(), 'currency' => $request['currency']];
    }

    /**
     * Whether the pay link of this sCommerce accepts the method for a placed order. After 1.4.2 only the method saved in
     * the order; any other, or an order without one, gets "nothing due" (409).
     */
    private static function payLinkTakes(Model $order, string $key): bool
    {
        if (!method_exists($order, 'allowsPaymentCollection')) {
            return true; // 1.4.2
        }

        $info = $order->getAttribute('payment_info');

        return is_array($info) && ($info['method'] ?? null) === $key;
    }

    /**
     * The latest aFina payment of an order, for the theme's thank-you page. Found by the order
     * identifier that the return URL carries, never by a numeric id; no amounts or customer data.
     * Null when the order is unknown or deleted or has no aFina payment.
     *
     * @return array{payment_id: string, method: string, kind: string, status: string, pending_stage: ?string}|null
     */
    public function orderPayment(string $identifier): ?array
    {
        $order = $this->order(['identifier' => $identifier]);
        $payment = $order === null ? null : DB::table('afina_payments')
            ->where('commerce_source', OrderMapper::SOURCE)
            ->where('order_local_type', self::ORDER_TYPE)
            ->where('order_local_id', (string) $order->getKey())
            ->orderByDesc('id')
            ->first(['uuid', 'method_code', 'ledger_kind', 'status', 'pending_stage']);

        return $payment === null ? null : [
            'payment_id' => (string) $payment->uuid,
            'method' => (string) $payment->method_code,
            'kind' => (string) $payment->ledger_kind,
            'status' => (string) $payment->status,
            'pending_stage' => PaymentStatus::stage((string) $payment->status, $payment->pending_stage),
        ];
    }

    /** @return string|null why the connection cannot take payments, null when it can */
    private function usable(Connection $connection): ?string
    {
        return match (true) {
            $connection->status() !== 'active' => 'connection_' . $connection->status(),
            !$connection->hasCredentials() => 'connection_without_credentials',
            !$this->providers->has($connection->provider()) => 'provider_unavailable',
            default => null,
        };
    }

    /** The row's connection when it is of that environment, else the only usable one of the same provider (same account first). */
    private function forEnvironment(Connection $connection, string $environment): ?Connection
    {
        if ($connection->environment() === $environment) {
            return $connection;
        }

        $candidates = array_values(array_filter($this->connections->list($connection->provider(), 'active'),
            fn (Connection $c) => $c->environment() === $environment && $this->usable($c) === null));
        $sameAccount = array_values(array_filter($candidates, static fn (Connection $c) => $c->accountKey() === $connection->accountKey()));

        return $sameAccount[0] ?? (count($candidates) === 1 ? $candidates[0] : null);
    }

    /** By identifier only, never by a client-sent numeric id; deleted orders are not paid. */
    private function order(array $data): ?Model
    {
        $request = is_array($data['payment_request'] ?? null) ? $data['payment_request'] : [];

        foreach ([$request['orderIdentifier'] ?? null, $data['identifier'] ?? null, $data['order'] ?? null] as $identifier) {
            if (is_string($identifier) && trim($identifier) !== '') {
                return self::open($this->adapter->orders()->where('identifier', trim($identifier))->first());
            }
        }

        return null;
    }

    private static function open(?Model $order): ?Model
    {
        return $order !== null && $order->getAttribute('deleted_at') === null ? $order : null;
    }

    /**
     * The request sCommerce computed (checkout with a schedule, pay links, pay buttons), or the
     * same computation when it passed none (checkout without a schedule).
     *
     * @return array{kind: string, amount: float, currency: string, scheduleItem: string}|string an error code
     */
    private function request(Model $order, array $data): array|string
    {
        $currency = strtoupper((string) $order->getAttribute('currency'));
        $request = $data['payment_request'] ?? null;

        if ($request === null) {
            $installment = PaymentSchedule::nextPayment($order, (new PaymentFlow())->summary($order));

            if ($installment === null || !PaymentSchedule::isDue($installment, $order)) {
                return self::NOTHING_DUE;
            }

            $request = PaymentSchedule::paymentRequest($order, $installment);
        }

        if (!is_array($request) || !in_array($request['kind'] ?? null, self::KINDS, true)
            || strtoupper((string) ($request['currency'] ?? '')) !== $currency
            || (string) ($request['orderIdentifier'] ?? '') !== (string) $order->getAttribute('identifier')
            || !is_numeric($request['amount'] ?? null) || (float) $request['amount'] <= 0) {
            return self::REQUEST_INVALID;
        }

        return ['kind' => $request['kind'], 'amount' => (float) $request['amount'], 'currency' => $currency,
            'scheduleItem' => (string) ($request['scheduleItem'] ?? '1')];
    }

    /** @return array{0: string, 1: int} the stored checkout environment and actor */
    public static function context(Model $order): array
    {
        $meta = OrderMapper::json($order->getAttributes()['meta'] ?? null);
        $context = is_array($meta['integration'] ?? null) ? $meta['integration'] : null;

        // As sCommerce: no context is live; any stored value other than "live" is test.
        $environment = $context === null || ($context['environment'] ?? null) === 'live' ? 'live' : 'test';

        return [$environment, (int) ($context['actorId'] ?? 0)];
    }

    /** The order uuid when it has one: opaque, no personal data. */
    private static function opaqueRef(Model $order): string
    {
        $uuid = $order->getAttributes()['uuid'] ?? null;

        return is_string($uuid) && $uuid !== '' ? $uuid : 'order-' . $order->getKey();
    }

    private static function refusal(string $code, string $message): array
    {
        return ['success' => false, 'message' => __('aFina::global.' . $message), 'error_code' => $code];
    }
}
