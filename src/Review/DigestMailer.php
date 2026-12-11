<?php

namespace Elcreator\aFina\Review;

/** Sends the operator digest. Bound to the site's own mail settings; a test swaps it. */
interface DigestMailer
{
    /** @throws ReviewException when the mail was not sent */
    public function send(string $to, string $subject, string $body): void;
}
