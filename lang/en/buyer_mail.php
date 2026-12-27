<?php

/*
 * Texts of the e-mails to buyers until the shop saves its own (BuyerMail\MailTemplateSetting). Keep {{ params.NAME }} and
 * {% if params.NAME %}...{% endif %} as they are; BuyerMail\MailTemplate lists the names of each purpose.
 */
return [
    'invoice' => [
        'subject' => 'Invoice {{ params.INVOICE_NUMBER }} for order {{ params.ORDER_NUMBER }}',
        'body' => '<p>Hello,</p>'
            . '{% if params.PAID %}<p>Thank you for your payment.</p>{% endif %}'
            . '{% if params.ATTACHED %}<p>Invoice {{ params.INVOICE_NUMBER }} for your order {{ params.ORDER_NUMBER }} is attached.</p>{% endif %}'
            . '{% if params.DOCUMENT_URL %}<p><a href="{{ params.DOCUMENT_URL }}">Open invoice {{ params.INVOICE_NUMBER }}</a> for your order {{ params.ORDER_NUMBER }}.</p>{% endif %}'
            . '<p>{{ params.SHOP_NAME }}</p>',
    ],
    'proforma' => [
        'subject' => 'Proforma invoice {{ params.PROFORMA_NUMBER }} for order {{ params.ORDER_NUMBER }}',
        'body' => '<p>Hello,</p>'
            . '<p>Please pay {% if params.TOTAL %}{{ params.TOTAL }} {% endif %}for your order {{ params.ORDER_NUMBER }}{% if params.DUE_DATE %} by {{ params.DUE_DATE }}{% endif %}.</p>'
            . '{% if params.ATTACHED %}<p>Proforma invoice {{ params.PROFORMA_NUMBER }} is attached.</p>{% endif %}'
            . '{% if params.DOCUMENT_URL %}<p><a href="{{ params.DOCUMENT_URL }}">Open proforma invoice {{ params.PROFORMA_NUMBER }}</a></p>{% endif %}'
            . '<p>{{ params.SHOP_NAME }}</p>',
    ],
    'correction' => [
        'subject' => 'Correction {{ params.CORRECTION_NUMBER }}{% if params.INVOICE_NUMBER %} to invoice {{ params.INVOICE_NUMBER }}{% endif %}',
        'body' => '<p>Hello,</p>'
            . '<p>We issued correction {{ params.CORRECTION_NUMBER }}{% if params.INVOICE_NUMBER %} to invoice {{ params.INVOICE_NUMBER }}{% endif %} for your order {{ params.ORDER_NUMBER }}.</p>'
            . '{% if params.ATTACHED %}<p>The document is attached.</p>{% endif %}'
            . '{% if params.DOCUMENT_URL %}<p><a href="{{ params.DOCUMENT_URL }}">Open the document</a></p>{% endif %}'
            . '<p>{{ params.SHOP_NAME }}</p>',
    ],
    'payment_thanks' => [
        'subject' => 'Thank you for your payment for order {{ params.ORDER_NUMBER }}',
        'body' => '<p>Hello,</p>'
            . '<p>Thank you for your payment for order {{ params.ORDER_NUMBER }}.</p>'
            . '<p>{{ params.SHOP_NAME }}</p>',
    ],
];
