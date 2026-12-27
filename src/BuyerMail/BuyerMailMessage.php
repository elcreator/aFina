<?php

namespace Elcreator\aFina\BuyerMail;

/** One e-mail to send, without its text. Holds the address and maybe the buyer's link: never store or log it. */
final readonly class BuyerMailMessage
{
    /**
     * @param string $id of the ledger; the same for every attempt
     * @param list<string> $languages of the text, the preferred one first; `en` is the last
     * @param array<string, string|bool> $params raw values of MailTemplate::PARAMS and FLAGS of the purpose, '' when not known;
     *        {@see MailFormat} writes the dates and amounts the way the language of the text does
     * @param ?string $attachmentName null without an attachment
     * @param string $attachment the content of a PDF
     */
    public function __construct(
        public string $id,
        public string $purpose,
        public array $languages,
        #[\SensitiveParameter] public string $recipient,
        #[\SensitiveParameter] public array $params,
        public ?string $attachmentName = null,
        #[\SensitiveParameter] public string $attachment = '',
    ) {
    }

    /** The name of the template in a language, such as `invoice.sk`. */
    public function template(string $language): string
    {
        return $this->purpose . '.' . $language;
    }
}
