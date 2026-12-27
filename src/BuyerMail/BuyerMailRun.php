<?php

namespace Elcreator\aFina\BuyerMail;

use Elcreator\aFina\Commerce\NotFoundException;
use Elcreator\aFina\Commerce\OrderProviderInterface;
use Elcreator\aFina\Commerce\OrderSnapshot;
use Elcreator\aFina\Documents\BuyerLink;
use Elcreator\aFina\Documents\DocumentFile;
use Elcreator\aFina\Documents\DocumentFileException;
use Elcreator\aFina\Documents\DocumentFiles;
use Elcreator\aFina\Documents\DocumentLink;
use Elcreator\aFina\Documents\DocumentQueries;
use Elcreator\aFina\Documents\Issuers\OrderIdentity;
use Elcreator\aFina\Documents\LegalDocument;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;

/**
 * Sends the e-mails that are due: aFina's own through the {@see BuyerMailTransport}, those of a service through its
 * {@see SendsBuyerMail}. All that can fail without sending happens before the claim, so a run that breaks off there
 * costs nothing; after it, only a certain refusal is tried again.
 */
final class BuyerMailRun
{
    private const BATCH = 50;
    private const MAX_SECONDS = 50;
    /** Until an e-mail that cannot be prepared is tried again. */
    private const PREPARE_SECONDS = 900;
    private const RETRY_SECONDS = 300;
    private const MAX_RETRY_SECONDS = 21600;

    /** @param \Closure(): ?OrderProviderInterface $orders the site's order source, null when it has none */
    public function __construct(
        private BuyerMails $mails,
        private BuyerMailSenders $senders,
        private BuyerMailTransport $transport,
        private DocumentQueries $documents,
        private DocumentFiles $files,
        private \Closure $orders,
        private ?LoggerInterface $log = null,
    ) {
    }

    /** @return array{sent: int, not_sent: int, unclear: int} not_sent: skipped, refused or to be tried again */
    public function run(): array
    {
        $report = ['sent' => 0, 'not_sent' => 0, 'unclear' => 0];
        $this->mails->tidy();
        $services = array_filter($this->senders->all(), static fn (BuyerMailSender $sender) => $sender instanceof SendsBuyerMail);
        $due = $this->mails->due(array_keys($services), self::BATCH);
        $orders = $due === [] ? null : ($this->orders)();
        $until = microtime(true) + self::MAX_SECONDS;

        foreach ($orders === null ? [] : $due as $mail) {
            if (microtime(true) >= $until) {
                break;
            }

            try {
                $this->one($mail, $orders, $services);
            } catch (\Throwable $e) {
                $this->warn('An e-mail to a buyer could not be prepared.', $mail, $e);
                $this->mails->postpone($mail->id, 'NOT_PREPARED', self::PREPARE_SECONDS);
            }

            $report[match ($this->mails->find($mail->id)?->status) {
                BuyerMail::SENT => 'sent',
                BuyerMail::SENDING, BuyerMail::UNCONFIRMED => 'unclear',
                default => 'not_sent',
            }]++;
        }

        return $report;
    }

    /** @param array<string, SendsBuyerMail> $services */
    private function one(BuyerMail $mail, OrderProviderInterface $orders, array $services): void
    {
        try {
            $order = $orders->get($mail->order->localId);
        } catch (NotFoundException) {
            // Without an order nothing tells whether the e-mail is about this shop or another one with the same database.
            $this->mails->postpone($mail->id, BuyerMail::ORDER_UNKNOWN, self::PREPARE_SECONDS);

            return;
        }

        if (OrderIdentity::of($order)->toArray() !== $mail->order->toArray()) {
            // The id belongs to another shop or environment, whose orders cannot be read here.
            $this->mails->postpone($mail->id, 'OTHER_ORDER', self::PREPARE_SECONDS);

            return;
        }

        if ($mail->sender === BuyerMail::SERVICE) {
            $claim = $this->mails->claim($mail->id, $mail->provider, $order);
            $claim !== null && $this->settle($claim, static fn () => $services[$mail->provider]->send($claim, $order));

            return;
        }

        if (!$this->mails->stillWanted($mail, $order)) {
            return;
        }

        $prepared = $this->prepare($mail, $order);

        if (is_string($prepared)) {
            $this->mails->postpone($mail->id, $prepared, self::PREPARE_SECONDS);

            return;
        }

        $claim = $this->mails->claim($mail->id, BuyerMail::AFINA, $order);

        if ($claim !== null && isset($prepared['params']['PAID'])) {
            // The payment may have been told after the due e-mails were read.
            $prepared['params']['PAID'] = $claim->mail->paid;
        }

        $claim !== null && $this->settle($claim, fn () => $this->transport->send(new BuyerMailMessage($mail->id, $mail->purpose,
            MailTemplateSetting::languages($order->lang, self::site('s_lang_default'), self::site('lang_code')), $claim->recipient, ...$prepared)));
    }

    /** @param \Closure(): MailOutcome $send */
    private function settle(MailClaim $claim, \Closure $send): void
    {
        try {
            $outcome = $send();
        } catch (\Throwable $e) {
            $this->warn('It is not known whether an e-mail to a buyer was sent.', $claim->mail, $e);
            $outcome = MailOutcome::unknown('EXCEPTION');
        }

        $wait = min(self::MAX_RETRY_SECONDS, self::RETRY_SECONDS * 2 ** min(10, max(0, $claim->mail->attempts - 1)));

        match ($outcome->status) {
            BuyerMail::SENT => $this->mails->sent($claim->id, $claim->token),
            BuyerMail::FAILED => $this->mails->refused($claim->id, $claim->token, $outcome->code, $outcome->retry ? new \DateTimeImmutable('@' . (\Carbon\Carbon::now()->getTimestamp() + $wait)) : null),
            default => $this->mails->unknown($claim->id, $claim->token, $outcome->code),
        };
    }

    /** @return array{params: array<string, string|bool>, attachmentName?: string, attachment?: string}|string why it cannot be sent yet */
    private function prepare(BuyerMail $mail, OrderSnapshot $order): array|string
    {
        $params = [
            'ORDER_NUMBER' => (string) ($order->reference ?? $order->localId),
            'CUSTOMER_NAME' => (string) ($order->customer->name ?? $order->customer->company ?? ''),
            'SHOP_NAME' => self::site('site_name'),
        ];

        if ($mail->purpose === BuyerMail::PAYMENT_THANKS) {
            return ['params' => $params];
        }

        $document = $this->documents->find($mail->occasion);

        if ($document === null || trim((string) $document->number) === '') {
            return 'NO_NUMBER';
        }

        $total = $document->totals?->total;
        $due = ['DUE_DATE' => (string) $document->dates?->payment];
        $params += [
            'TOTAL' => $total === null ? '' : $total->toDecimalString() . ' ' . $total->currency,
            'ISSUE_DATE' => (string) $document->dates?->issue,
            'ATTACHED' => false,
            'DOCUMENT_URL' => '',
        ] + match ($mail->purpose) {
            BuyerMail::PROFORMA => $due + ['PROFORMA_NUMBER' => $document->number],
            BuyerMail::CORRECTION => ['CORRECTION_NUMBER' => $document->number, 'INVOICE_NUMBER' => $this->correctedNumber($document)],
            default => $due + ['INVOICE_NUMBER' => $document->number, 'PAID' => $mail->paid],
        };

        $problem = 'NO_FILE_OR_LINK';

        if (($pdf = self::pdf($document)) !== null) {
            try {
                $stream = $this->files->read($pdf);

                try {
                    $content = stream_get_contents($stream);
                } finally {
                    fclose($stream);
                }

                if ($content !== false && strlen($content) === $pdf->size) {
                    $name = trim((string) preg_replace('/[^\p{L}\p{N}._ -]+/u', '-', $document->number), '-. ');

                    return ['params' => ['ATTACHED' => true] + $params, 'attachmentName' => ($name === '' ? $mail->purpose : $name) . '.pdf', 'attachment' => $content];
                }
            } catch (DocumentFileException $e) {
                $this->warn('The file of a document cannot be attached to an e-mail.', $mail, $e);
            }

            $problem = 'FILE_UNREADABLE';
        }

        $url = BuyerLink::opened($document->id, DB::table('afina_documents')->where('uuid', $document->id)->value(BuyerLink::COLUMN));

        return $url === null ? $problem : ['params' => ['DOCUMENT_URL' => $url] + $params];
    }

    /** The PDF that is the document, or the newest rendering of it. */
    private static function pdf(LegalDocument $document): ?DocumentFile
    {
        foreach ([...$document->filesOf(DocumentFile::ORIGINAL), ...array_reverse($document->filesOf(DocumentFile::VISUAL))] as $file) {
            if ($file->mime === 'application/pdf' && $file->available()) {
                return $file;
            }
        }

        return null;
    }

    private function correctedNumber(LegalDocument $document): string
    {
        foreach ($document->linksOf(DocumentLink::DOCUMENT) as $link) {
            if (in_array($link->relation, ['corrects', 'cancels'], true)) {
                return (string) $this->documents->find($link->id)?->number;
            }
        }

        return '';
    }

    private static function site(string $setting): string
    {
        return function_exists('evo') ? trim((string) evo()->getConfig($setting)) : '';
    }

    /** Only the class of an exception: its message may hold the address. */
    private function warn(string $message, BuyerMail $mail, \Throwable $e): void
    {
        try {
            $this->log?->warning("aFina: {$message}", ['mail' => $mail->id, 'exception' => $e::class]);
        } catch (\Throwable) {
        }
    }
}
