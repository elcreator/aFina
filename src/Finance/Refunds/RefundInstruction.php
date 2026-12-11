<?php

namespace Elcreator\aFina\Finance\Refunds;

use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\Payments\PaymentLine;

/** One request to return money of a captured payment, as a manager or an adapter gives it. */
final readonly class RefundInstruction
{
    public string $reason;

    /**
     * @param string $paymentId aFina payment uuid
     * @param string $idempotencyKey the caller's stable key of this request (e.g. sCommerce `refund/<order>/<row>/<nonce>`);
     *        the same key always returns the same refund
     * @param string $actorId who asked, e.g. `manager:42`
     * @param string|null $captureRef providerFactId of the capture to return; null: the payment's only capture
     * @param string|null $environment the environment the caller's stored context expects; null: not checked
     * @param list<PaymentLine> $lines the order lines this refund returns money for, each line key once, together at most
     *        the amount; PaymentRefunded carries them. Empty: the refund names no lines.
     * @param (\Closure(): void)|null $guard runs under the payment lock just before a new refund is reserved (never for an
     *        existing one of this key); throws to reserve nothing, e.g. when the caller's own decision changed meanwhile
     */
    public function __construct(
        public string $paymentId,
        public Money $money,
        public string $idempotencyKey,
        public string $actorId,
        string $reason = '',
        public ?string $captureRef = null,
        public ?string $environment = null,
        public array $lines = [],
        public ?\Closure $guard = null,
    ) {
        if ($idempotencyKey === '' || $idempotencyKey !== trim($idempotencyKey) || strlen($idempotencyKey) > 191) {
            throw new \InvalidArgumentException('A refund idempotency key is 1 to 191 bytes without surrounding whitespace.');
        }

        if (trim($actorId) === '' || strlen($actorId) > 64) {
            throw new \InvalidArgumentException('A refund actor id is 1 to 64 bytes.');
        }

        if ($money->amount_minor <= 0) {
            throw new \InvalidArgumentException('A refund returns a positive amount.');
        }

        $keys = [];
        $sum = 0;

        foreach ($lines as $i => $line) {
            if (!$line instanceof PaymentLine || $i !== count($keys) || isset($keys[$line->lineKey])) {
                throw new \InvalidArgumentException('Refund lines are a list of PaymentLine, each line key once.');
            }

            $keys[$line->lineKey] = true;
            $sum += $line->amountMinor;
        }

        if ($sum > $money->amount_minor) {
            throw new \InvalidArgumentException('Refund lines return at most the refund amount.');
        }

        $this->reason = mb_substr(trim($reason), 0, 255);
    }
}
