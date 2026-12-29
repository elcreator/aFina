<?php

namespace Elcreator\aFina\BuyerMail;

/**
 * Optional for a {@see BuyerMailSender}: aFina asks it for the PDF of one of its documents when aFina is to e-mail the
 * document and has neither a file nor a buyer's link. The e-mail goes out once DocumentRegistry has either.
 */
interface ProvidesDocumentFile extends BuyerMailSender
{
    /**
     * Only queue the work and return: aFina is in the middle of sending e-mails. Called outside database transactions, and
     * again about every 15 minutes while the file is missing. An exception is logged by its class and changes nothing.
     *
     * @param BuyerMail $mail the document is `$mail->occasion`, its connection `$mail->connectionId`
     */
    public function provideFile(BuyerMail $mail): void;
}
