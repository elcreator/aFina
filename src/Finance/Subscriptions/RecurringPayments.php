<?php

namespace Elcreator\aFina\Finance\Subscriptions;

use Elcreator\aFina\Addresses\AddressCheck;
use Elcreator\aFina\Addresses\AddressRule;
use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Finance\Contracts\ChangesPriceWhenPaid;
use Elcreator\aFina\Finance\Contracts\ExpiresCheckout;
use Elcreator\aFina\Finance\Contracts\RecurringProvider;
use Elcreator\aFina\Finance\Data\CheckoutExpiryRequest;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\ProviderFact;
use Elcreator\aFina\Finance\Data\ScopedCredentials;
use Elcreator\aFina\Finance\Data\SubscriptionCheckout;
use Elcreator\aFina\Finance\Data\SubscriptionCheckoutRequest;
use Elcreator\aFina\Finance\Data\SubscriptionRequest;
use Elcreator\aFina\Finance\Data\SubscriptionResult;
use Elcreator\aFina\Finance\Data\SubscriptionState;
use Elcreator\aFina\Finance\FinanceException;
use Elcreator\aFina\Finance\Payments\AddressRequiredException;
use Elcreator\aFina\Finance\Payments\QuarantineException;
use Elcreator\aFina\Finance\ProviderRegistry;
use Elcreator\aFina\Operations\OperationClass;
use Elcreator\aFina\Operations\OperationContext;
use Elcreator\aFina\Operations\OperationNotSentException;
use Elcreator\aFina\Operations\OperationQueries;
use Elcreator\aFina\Operations\OperationRejectedException;
use Elcreator\aFina\Operations\OperationRequest;
use Elcreator\aFina\Operations\OperationResult;
use Elcreator\aFina\Operations\OperationRunner;
use Elcreator\aFina\Operations\OperationState;

/**
 * Subscription calls to a recurring provider (Contracts\RecurringProvider) for packages such as a subscriptions
 * manager. Mechanics only, no policy: who may change a plan, and when, is the caller's decision.
 *
 * Every call checks that the connection is active, that the caller's execution context names its exact
 * environment and account, and that the provider declares `recurring`. Mutations run through the
 * OperationRunner, at most once per caller key (a repeat returns the recorded outcome, never a second call),
 * as financial writes: a price change may charge at once. A state the provider answers with is recorded at once
 * (SubscriptionStates), so SubscriptionChanged need not wait for the notification; the notification then
 * changes nothing.
 *
 * A downgrade at the period end is schedulePriceChange(): the provider applies it itself, so no timer of the
 * site decides which price the renewal is billed at.
 */
final class RecurringPayments
{
    public const SCOPE = 'finance.subscription';

    /** @param AddressRule|null $addressRule whether a given address has to be complete; null: never checked */
    public function __construct(
        private ConnectionRepository $connections,
        private ProviderRegistry $providers,
        private OperationRunner $runner,
        private SubscriptionStates $states,
        private ?AddressRule $addressRule = null,
        private OperationQueries $operations = new OperationQueries(),
    ) {
    }

    /**
     * Opens a hosted checkout for a new subscription. The subscription, its state and its first invoice
     * arrive by notification, never from the customer's return to the site.
     *
     * @param string $localRef the opaque subscriber reference the provider echoes back (e.g. the package's subscription id)
     * @param string $idempotencyKey the caller's key of this checkout intent
     * @param array<string, scalar> $metadata bounded, no secrets or personal data
     * @param PostalAddress|null $billingAddress the payer's address for the provider; not stored and not part of the
     *        intent, so the same key with another address returns the first outcome. Null: not given and not checked
     * @throws AddressRequiredException while every order needs an address and the given one is not complete; nothing was
     *         sent. A repeated key whose first call was sent returns its outcome instead
     */
    public function checkout(
        ExecutionContext $context,
        string $localRef,
        string $priceRef,
        string $successUrl,
        string $cancelUrl,
        string $idempotencyKey,
        ?string $customerRef = null,
        int $quantity = 1,
        array $metadata = [],
        #[\SensitiveParameter] ?PostalAddress $billingAddress = null,
    ): SubscriptionCheckout {
        [$connection, $provider] = $this->bind($context);

        if ($localRef === '' || strlen($localRef) > 191 || $priceRef === '' || strlen($priceRef) > 191 || $quantity < 1) {
            throw new FinanceException('A subscription checkout needs a local reference and a price of 1 to 191 bytes and a quantity of at least 1.');
        }

        foreach ([$successUrl, $cancelUrl] as $url) {
            if (strlen($url) > 2048 || !preg_match('#^https?://[^\s]+$#iD', $url)) {
                throw new FinanceException('Checkout return addresses are absolute http(s) URLs.');
            }
        }

        $missing = $billingAddress !== null && $this->addressRule?->enforced() === true ? AddressCheck::missing($billingAddress) : [];

        $request = $this->operation($connection, $context, 'checkout', $localRef, $idempotencyKey, [
            'local_ref' => $localRef, 'price_ref' => $priceRef, 'customer_ref' => $customerRef, 'quantity' => $quantity,
            'success_url' => $successUrl, 'cancel_url' => $cancelUrl, 'metadata' => $metadata,
        ]);

        // Nothing is recorded for a refused address; a key whose call was sent has an outcome to return.
        if ($missing !== [] && in_array($this->operations->states([$request->idempotencyKey])[$request->idempotencyKey] ?? null, [null, OperationState::PENDING], true)) {
            throw new AddressRequiredException($missing);
        }

        $refused = false;
        $operation = $this->runner->run($request, function (OperationContext $op) use ($missing, &$refused, $provider, $connection, $context, $localRef, $priceRef,
            $successUrl, $cancelUrl, $customerRef, $quantity, $metadata, $billingAddress): mixed {
            // The call that was under way above did not reach the provider after all, so this one would send the address.
            if ($missing !== []) {
                $refused = true;

                throw new OperationNotSentException('The address of the payer is not complete.');
            }

            return self::answered($provider->checkout(new SubscriptionCheckoutRequest($connection, $context, $op->operationId,
                $op->idempotencyKey, $this->credentials($connection), $localRef, $priceRef, $successUrl, $cancelUrl, $customerRef, $quantity, $metadata, $billingAddress)));
        });

        if ($refused) {
            throw new AddressRequiredException($missing);
        }

        return match ($operation->state) {
            OperationState::SUCCEEDED => SubscriptionCheckout::fromArray((array) $operation->result),
            OperationState::FAILED => new SubscriptionCheckout(OutcomeStatus::REJECTED, errorCode: self::errorCode($operation->error)),
            default => new SubscriptionCheckout(OutcomeStatus::UNKNOWN),
        };
    }

    /**
     * Closes a hosted checkout before its own expiry, e.g. to open a new one at once. Only for a provider with the
     * ExpiresCheckout capability (canExpireCheckout()); for any other the caller waits for SubscriptionCheckout::$expiresAt.
     * CONFIRMED when closed, REJECTED (e.g. `checkout_completed`) without effect, UNKNOWN when unclear.
     *
     * @throws FinanceException when the provider cannot expire a checkout
     */
    public function expireCheckout(ExecutionContext $context, string $checkoutRef, string $idempotencyKey): SubscriptionCheckout
    {
        [$connection, $provider] = $this->bind($context);

        if (!$provider instanceof ExpiresCheckout) {
            throw new FinanceException("Payment provider {$connection->provider()} cannot expire a checkout.");
        }

        if ($checkoutRef === '' || strlen($checkoutRef) > 191) {
            throw new FinanceException('A checkout to expire is named by 1 to 191 bytes.');
        }

        $operation = $this->runner->run(
            $this->operation($connection, $context, 'expire_checkout', $checkoutRef, $idempotencyKey, ['checkout_ref' => $checkoutRef]),
            fn (OperationContext $op) => self::expired($provider->expireCheckout(new CheckoutExpiryRequest($connection, $context, $op->operationId,
                $op->idempotencyKey, $this->credentials($connection), $checkoutRef))),
        );

        return match ($operation->state) {
            OperationState::SUCCEEDED => SubscriptionCheckout::fromArray((array) $operation->result),
            OperationState::FAILED => new SubscriptionCheckout(OutcomeStatus::REJECTED, $checkoutRef, errorCode: self::errorCode($operation->error)),
            default => new SubscriptionCheckout(OutcomeStatus::UNKNOWN, $checkoutRef),
        };
    }

    /** Whether the connection's provider can close a checkout early (expireCheckout()). */
    public function canExpireCheckout(ExecutionContext $context): bool
    {
        return $this->bind($context)[1] instanceof ExpiresCheckout;
    }

    /** Whether the connection's provider can change a price only once its top-up is paid (changePriceNow(whenPaid: true)). */
    public function canChangePriceWhenPaid(ExecutionContext $context): bool
    {
        return $this->bind($context)[1] instanceof ChangesPriceWhenPaid;
    }

    /**
     * Moves the subscription to $priceRef now, invoicing the prorated difference at once (e.g. an upgrade).
     *
     * With $whenPaid the price moves only once that invoice is paid (ChangesPriceWhenPaid, e.g. Stripe
     * `pending_if_incomplete`): the result is PENDING with a state that still bills the old price and names the unpaid
     * invoice as its pendingUpdate, and SubscriptionChanged carries it as `pending_update`; the new price follows by
     * notification once paid. A provider without that capability is refused, never asked for an unpaid upgrade.
     *
     * @throws FinanceException with $whenPaid for a provider without ChangesPriceWhenPaid
     */
    public function changePriceNow(ExecutionContext $context, string $subscriptionRef, string $priceRef, string $idempotencyKey, bool $whenPaid = false): SubscriptionResult
    {
        if ($whenPaid) {
            $provider = $this->bind($context)[1];

            if (!$provider instanceof ChangesPriceWhenPaid) {
                throw new FinanceException('The payment provider cannot change a price only once its top-up is paid.');
            }

            return $this->mutate('change_now_when_paid', $context, $subscriptionRef, $idempotencyKey, $priceRef, false,
                static fn (RecurringProvider $p, SubscriptionRequest $r) => $provider->changePriceWhenPaid($r));
        }

        return $this->mutate('change_now', $context, $subscriptionRef, $idempotencyKey, $priceRef, false,
            static fn (RecurringProvider $p, SubscriptionRequest $r) => $p->changePriceNow($r));
    }

    /** Schedules $priceRef from the end of the current period (e.g. a downgrade); the provider applies it. */
    public function schedulePriceChange(ExecutionContext $context, string $subscriptionRef, string $priceRef, string $idempotencyKey): SubscriptionResult
    {
        return $this->mutate('change_at_period_end', $context, $subscriptionRef, $idempotencyKey, $priceRef, true,
            static fn (RecurringProvider $p, SubscriptionRequest $r) => $p->schedulePriceChange($r));
    }

    /** Ends the subscription at the period end, or now. No money is returned here: a refund goes through PaymentRefunder. */
    public function cancel(ExecutionContext $context, string $subscriptionRef, bool $atPeriodEnd, string $idempotencyKey): SubscriptionResult
    {
        return $this->mutate('cancel', $context, $subscriptionRef, $idempotencyKey, null, $atPeriodEnd,
            static fn (RecurringProvider $p, SubscriptionRequest $r) => $p->cancel($r));
    }

    /** Takes back a cancel at the period end. */
    public function resume(ExecutionContext $context, string $subscriptionRef, string $idempotencyKey): SubscriptionResult
    {
        return $this->mutate('resume', $context, $subscriptionRef, $idempotencyKey, null, false,
            static fn (RecurringProvider $p, SubscriptionRequest $r) => $p->resume($r));
    }

    /** Reads the subscription from the provider and records it, e.g. to reconcile a pending change. */
    public function subscription(ExecutionContext $context, string $subscriptionRef): SubscriptionState
    {
        [$connection, $provider] = $this->bind($context);
        $state = $provider->subscription(new SubscriptionRequest($connection, $context, '', '', $this->credentials($connection), $subscriptionRef));

        if ($state->subscriptionRef !== $subscriptionRef) {
            throw new FinanceException('The provider answered with another subscription.');
        }

        $this->record($connection, $state->withOrigin(SubscriptionState::ORIGIN_CALL), 'subscription-read');

        return $this->states->visible($state);
    }

    /** @param \Closure(RecurringProvider, SubscriptionRequest): SubscriptionResult $call */
    private function mutate(string $action, ExecutionContext $context, string $subscriptionRef, string $idempotencyKey, ?string $priceRef,
        bool $atPeriodEnd, \Closure $call): SubscriptionResult
    {
        [$connection, $provider] = $this->bind($context);

        if ($subscriptionRef === '' || strlen($subscriptionRef) > 128 || ($priceRef !== null && ($priceRef === '' || strlen($priceRef) > 191))) {
            throw new FinanceException('A subscription change names a subscription of 1 to 128 bytes and, for a price change, a price of 1 to 191 bytes.');
        }

        $operation = $this->runner->run(
            $this->operation($connection, $context, $action, $subscriptionRef, $idempotencyKey,
                ['subscription_ref' => $subscriptionRef, 'price_ref' => $priceRef, 'at_period_end' => $atPeriodEnd]),
            fn (OperationContext $op) => self::answer($call($provider, new SubscriptionRequest($connection, $context, $op->operationId,
                $op->idempotencyKey, $this->credentials($connection), $subscriptionRef, $priceRef, $atPeriodEnd)), $subscriptionRef),
        );

        $result = self::result($operation);

        if ($result->state !== null) {
            // Only an answer this call received wins a tie; one stored for a repeated key is as old as its call.
            $fresh = $operation->executed && !$operation->fenced;
            $this->record($connection, $result->state->withOrigin($fresh ? SubscriptionState::ORIGIN_CALL : SubscriptionState::ORIGIN_WEBHOOK),
                'operation:' . $operation->operationId);
            $result = new SubscriptionResult($result->status, $this->states->visible($result->state), $result->errorCode);
        }

        return $result;
    }

    /** @return array{0: Connection, 1: RecurringProvider} */
    private function bind(ExecutionContext $context): array
    {
        $connection = $this->connections->get($context->connectionId);

        if ($connection->status() !== 'active') {
            throw new FinanceException("Connection {$connection->id()} is not active.");
        }

        if ($connection->accountKeyProvisional()) {
            // Payments copy the account into their frozen context: none before the package bound the real one.
            throw new FinanceException("Connection {$connection->id()} has no bound account yet.");
        }

        if ($context->environment !== $connection->environment() || $context->accountKey !== $connection->accountKey()) {
            throw new FinanceException('The execution context does not match the connection environment or account.');
        }

        $provider = $this->providers->recurringProvider($connection->provider())
            ?? throw new FinanceException("Payment provider {$connection->provider()} does not bill subscriptions.");

        return [$connection, $provider];
    }

    /** @param array<string, mixed> $body */
    private function operation(Connection $connection, ExecutionContext $context, string $action, string $target, string $idempotencyKey, array $body): OperationRequest
    {
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 191) {
            throw new FinanceException('A subscription call needs an idempotency key of 1 to 191 bytes.');
        }

        return new OperationRequest(
            idempotencyKey: 'afina.subscription.' . $action . ':' . $connection->id() . ':' . hash('sha256', Jcs::encode([$target, $idempotencyKey])),
            class: OperationClass::FINANCIAL_WRITE,
            body: ['action' => $action] + $body,
            scope: self::SCOPE . '.' . $action,
            connectionId: $connection->id(),
            environment: $connection->environment(),
            accountKey: $connection->accountKey(),
            target: 'subscription:' . (strlen($target) <= 150 ? $target : hash('sha256', $target)),
            actorId: $context->actorId,
            correlationId: $context->correlationId,
            causationId: $context->causationId,
        );
    }

    private function credentials(Connection $connection): ScopedCredentials
    {
        return new ScopedCredentials(fn () => $this->connections->credentials($connection->id()));
    }

    /** Records a state the provider answered with; one that cannot be recorded waits for its notification. */
    private function record(Connection $connection, SubscriptionState $state, string $causationId): void
    {
        try {
            $this->states->apply($connection, $state, $causationId);
        } catch (QuarantineException) {
            // The notification of the same change brings it, or an operator sees its receipt.
        }
    }

    /** What the runner stores for a checkout answer: only an opened page counts as done. */
    private static function answered(SubscriptionCheckout $checkout): array
    {
        return match ($checkout->status) {
            OutcomeStatus::REJECTED => throw new OperationRejectedException($checkout->errorCode ?? 'rejected'),
            OutcomeStatus::UNKNOWN => throw new \RuntimeException('Provider outcome unknown.'),
            default => $checkout->toArray(),
        };
    }

    /** What the runner stores for an expiry answer: only a closed checkout counts as done. */
    private static function expired(SubscriptionCheckout $checkout): array
    {
        return match ($checkout->status) {
            OutcomeStatus::CONFIRMED => $checkout->toArray(),
            OutcomeStatus::REJECTED => throw new OperationRejectedException($checkout->errorCode ?? 'rejected'),
            default => throw new \RuntimeException('Provider outcome unknown.'),
        };
    }

    /** What the runner stores for a change answer; a rejection fails the operation, ambiguity keeps it unknown. */
    private static function answer(SubscriptionResult $result, string $subscriptionRef): array
    {
        if ($result->state !== null && $result->state->subscriptionRef !== $subscriptionRef) {
            throw new \RuntimeException('The provider answered with another subscription.');
        }

        return match ($result->status) {
            OutcomeStatus::REJECTED => throw new OperationRejectedException($result->errorCode ?? 'rejected'),
            OutcomeStatus::UNKNOWN => throw new \RuntimeException('Provider outcome unknown.'),
            default => $result->toArray(),
        };
    }

    private static function result(OperationResult $operation): SubscriptionResult
    {
        return match (true) {
            $operation->state === OperationState::SUCCEEDED => SubscriptionResult::fromArray((array) $operation->result),
            $operation->state === OperationState::FAILED => SubscriptionResult::rejected(self::errorCode($operation->error)),
            // Running under someone else's lease, or recorded but not sent yet: its outcome follows.
            $operation->retryable() => SubscriptionResult::pending(),
            default => SubscriptionResult::unknown(),
        };
    }

    /** The provider's code from the stored operation error ("<exception class>: <code>"). */
    private static function errorCode(?string $error): string
    {
        $code = preg_replace('/^[A-Za-z][A-Za-z0-9]*: /', '', (string) $error);

        return preg_match(ProviderFact::REASON, $code) ? $code : 'rejected';
    }
}
