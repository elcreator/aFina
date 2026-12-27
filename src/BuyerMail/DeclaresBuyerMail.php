<?php

namespace Elcreator\aFina\BuyerMail;

/**
 * Optional, for a Documents\Issuers\DocumentIssuer: whether buyers may get e-mails about the orders it issues for. A
 * service that delivers its documents in another way, such as over Peppol, answers false. An issuer without this
 * interface is mailed for, except those named in {@see BuyerMails::NOT_MAILED}.
 */
interface DeclaresBuyerMail
{
    /** Answered from local data. */
    public function mailsBuyer(): bool;
}
