<?php

namespace Elcreator\aFina\Finance\Contracts;

/**
 * Optional for a payment provider whose API requires the payer's contact to open a payment (e.g. an email on every
 * transaction). Finance then passes PaymentRequest::$payer with only the fields named here, as the order holds them:
 * never null when the method names a field, though any field may be null. Otherwise the payer is null.
 */
interface NeedsPayerContact
{
    /**
     * The contact fields create() needs for this method: a subset of Data\PayerContact::FIELDS. Ask for as few as
     * the API requires; an empty list means none. When a required field is missing, create() answers REJECTED
     * (e.g. `payer_contact_missing`) without calling the remote.
     *
     * @return list<string>
     */
    public function payerContactFields(string $methodCode): array;
}
