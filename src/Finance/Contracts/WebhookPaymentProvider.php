<?php

namespace Elcreator\aFina\Finance\Contracts;

use Elcreator\aFina\Finance\Data\ProviderFacts;
use Elcreator\aFina\Finance\Data\VerifiedNotification;
use Elcreator\aFina\Finance\Data\WebhookRequest;
use Elcreator\aFina\Finance\Webhooks\WebhookVerificationException;

/**
 * Two steps with distinct types, so unverified input can never be normalized:
 * verify() turns the raw request into a VerifiedNotification (or throws), and
 * normalize() accepts only that, possibly much later from the stored receipt.
 */
interface WebhookPaymentProvider
{
    /**
     * Checks signature, timestamp and replay bounds against the connection secret,
     * or authenticates a server-to-server status fetch for identifier-only notifications.
     *
     * @throws WebhookVerificationException
     */
    public function verify(WebhookRequest $request): VerifiedNotification;

    public function normalize(VerifiedNotification $notification): ProviderFacts;
}
