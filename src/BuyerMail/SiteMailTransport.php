<?php

namespace Elcreator\aFina\BuyerMail;

use EvolutionCMS\Mail;

/** The built-in transport: the texts of {@see MailTemplateSetting}, sent with the site's mail settings. */
final class SiteMailTransport implements BuyerMailTransport
{
    private const MAILER = 'MODxMailer';

    /** @var \Closure(): object */
    private \Closure $evo;

    /** @param (\Closure(): object)|null $evo the CMS, evo() by default */
    public function __construct(private MailTemplateSetting $templates, ?\Closure $evo = null)
    {
        $this->evo = $evo ?? static fn (): object => evo();
    }

    public function send(BuyerMailMessage $message): MailOutcome
    {
        // sendmail() reads these as several addresses or as a name.
        if (preg_match('/[,<>]/', $message->recipient) === 1) {
            return MailOutcome::refused('ADDRESS_NOT_SUPPORTED');
        }

        $template = $this->templates->find($message->purpose, $message->languages);

        if ($template === null) {
            return MailOutcome::refused('NO_TEMPLATE', true);
        }

        $subject = MailTemplate::render($template['subject'], $message->params, false);
        $body = MailTemplate::render($template['body'], $message->params, true);
        $evo = ($this->evo)();
        $own = $evo->getMail();
        // sendmail() takes its mailer from the container, and files only from the site's folder: so it gets one that is ready.
        $mailer = $own::class === Mail::class ? (new SiteMailer())->init($evo) : clone $own;
        $mailer->AltBody = MailTemplate::plain($body);

        if ($message->attachmentName !== null && !$mailer->addStringAttachment($message->attachment, $message->attachmentName, 'base64', 'application/pdf')) {
            return MailOutcome::refused('NOT_ATTACHED', true);
        }

        $shared = $evo->isShared(self::MAILER);
        $evo->instance(self::MAILER, $mailer);

        try {
            $sent = SiteMailer::quietly(static fn () => $evo->sendmail(['to' => $message->recipient, 'subject' => $subject, 'body' => $body]));
        } finally {
            $shared ? $evo->instance(self::MAILER, $own) : $evo->forgetInstance(self::MAILER);
        }

        return match (true) {
            $sent === true => MailOutcome::sent(),
            $mailer instanceof SiteMailer && $mailer->answerLost() => MailOutcome::unknown('SMTP_NO_ANSWER'),
            default => MailOutcome::refused('SENDMAIL_FAILED', true),
        };
    }
}
