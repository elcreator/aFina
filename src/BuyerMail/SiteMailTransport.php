<?php

namespace Elcreator\aFina\BuyerMail;

/**
 * The built-in transport: the texts of {@see MailTemplateSetting}, sent with the site's mail settings. A mailer the site
 * put in place of EVO's is not used, as it could log the e-mail or call a lost answer a refusal.
 */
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

        $params = MailFormat::params($message->params, $template['language']);
        $subject = MailTemplate::render($template['subject'], $params, false);
        $body = MailTemplate::render($template['body'], $params, true);
        $evo = ($this->evo)();
        // sendmail() takes its mailer from the container, and files only from the site's folder: so it gets one that is ready.
        $mailer = (new SiteMailer())->init($evo);
        $mailer->AltBody = MailTemplate::plain($body);

        if ($message->attachmentName !== null && !$mailer->addStringAttachment($message->attachment, $message->attachmentName, 'base64', 'application/pdf')) {
            return MailOutcome::refused('NOT_ATTACHED', true);
        }

        $own = $evo->isShared(self::MAILER) ? $evo->make(self::MAILER) : null;
        $evo->instance(self::MAILER, $mailer);

        try {
            $sent = $evo->sendmail(['to' => $message->recipient, 'subject' => $subject, 'body' => $body]);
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
