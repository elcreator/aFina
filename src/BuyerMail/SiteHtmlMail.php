<?php

namespace Elcreator\aFina\BuyerMail;

/**
 * Sends one ready HTML e-mail with the site's mail settings and tells how it ended. Neither the text nor an address gets
 * into the Event Log. A mailer the site put in place of EVO's is not used, as it could log the e-mail or call a lost
 * answer a refusal.
 *
 * @internal packages send with {@see PackageMails}
 */
final class SiteHtmlMail
{
    private const MAILER = 'MODxMailer';

    /** @var \Closure(): object */
    private \Closure $evo;

    /** @param (\Closure(): object)|null $evo the CMS, evo() by default */
    public function __construct(?\Closure $evo = null)
    {
        $this->evo = $evo ?? static fn (): object => evo();
    }

    /** Whether sendmail() takes the address as one: it reads these signs as several addresses or as a name. */
    public static function takes(#[\SensitiveParameter] string $address): bool
    {
        return preg_match('/[,<>]/', $address) !== 1;
    }

    /**
     * @param ?string $attachmentName null without an attachment
     * @param string $attachment the content of a PDF
     */
    public function send(#[\SensitiveParameter] string $recipient, #[\SensitiveParameter] string $subject, #[\SensitiveParameter] string $html,
        ?string $attachmentName = null, #[\SensitiveParameter] string $attachment = ''): MailOutcome
    {
        if (!self::takes($recipient)) {
            return MailOutcome::refused('ADDRESS_NOT_SUPPORTED');
        }

        $evo = ($this->evo)();
        // sendmail() takes its mailer from the container, and files only from the site's folder: so it gets one that is ready.
        $mailer = (new SiteMailer())->init($evo);
        $mailer->AltBody = MailTemplate::plain($html);

        if ($attachmentName !== null && !$mailer->addStringAttachment($attachment, $attachmentName, 'base64', 'application/pdf')) {
            return MailOutcome::refused('NOT_ATTACHED', true);
        }

        $own = $evo->isShared(self::MAILER) ? $evo->make(self::MAILER) : null;
        $evo->instance(self::MAILER, $mailer);

        try {
            $sent = $evo->sendmail(['to' => $recipient, 'subject' => $subject, 'body' => $html]);
        } finally {
            $own !== null ? $evo->instance(self::MAILER, $own) : $evo->forgetInstance(self::MAILER);
        }

        return match (true) {
            $sent === true => MailOutcome::sent(),
            $mailer->answerLost() => MailOutcome::unknown('SMTP_NO_ANSWER'),
            default => MailOutcome::refused('SENDMAIL_FAILED', true),
        };
    }
}
