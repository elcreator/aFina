<?php

namespace Elcreator\aFina\BuyerMail;

/**
 * A package whose service can send e-mails to buyers itself, registered in {@see BuyerMailSenders}. With it the package
 * says that it asks {@see BuyerMails} before every such e-mail; one that sends without it is not controlled by aFina.
 */
interface BuyerMailSender
{
    /** The provider id of the package's documents and connections, such as `fakturoid`. */
    public function provider(): string;

    /**
     * Why the service cannot send e-mails of the purpose on this connection: a stable code such as `PLAN_TOO_LOW`, at most
     * 64 characters; null when it can. Answered from local data. An exception leaves the e-mail undecided.
     *
     * @param string $purpose one of BuyerMail::PURPOSES
     */
    public function problem(string $environment, string $connectionId, string $purpose): ?string;
}
