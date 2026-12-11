<?php

namespace Elcreator\aFina\Webhooks;

use Elcreator\aFina\Connections\Connection;

/** A handoff that reports the receipt state it left, so the intake can answer a crash with 503. */
interface ReportingWebhookHandoff extends WebhookHandoff
{
    /**
     * @return string the receipt state this handoff left: `processed` or `quarantined` when settled, `received`
     *                while queued, `failed` when processing crashed or `processing` while another delivery holds the
     *                receipt (the intake then answers 503 so the sender retries)
     */
    public function handoffReporting(string $receiptId, Connection $connection, VerifiedWebhook $webhook, string $rawBody): string;
}
