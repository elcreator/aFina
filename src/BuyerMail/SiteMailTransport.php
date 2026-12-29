<?php

namespace Elcreator\aFina\BuyerMail;

/** The built-in transport: the texts of {@see MailTemplateSetting}, sent with the site's mail settings ({@see SiteHtmlMail}). */
final class SiteMailTransport implements BuyerMailTransport
{
    private SiteHtmlMail $mail;

    /** @param (\Closure(): object)|null $evo the CMS, evo() by default */
    public function __construct(private MailTemplateSetting $templates, ?\Closure $evo = null)
    {
        $this->mail = new SiteHtmlMail($evo);
    }

    public function send(BuyerMailMessage $message): MailOutcome
    {
        if (!SiteHtmlMail::takes($message->recipient)) {
            return MailOutcome::refused('ADDRESS_NOT_SUPPORTED');
        }

        $template = $this->templates->find($message->purpose, $message->languages);

        if ($template === null) {
            return MailOutcome::refused('NO_TEMPLATE', true);
        }

        $params = MailFormat::params($message->params, $template['language']);

        return $this->mail->send($message->recipient, MailTemplate::render($template['subject'], $params, false), MailTemplate::render($template['body'], $params, true),
            $message->attachmentName, $message->attachment);
    }
}
