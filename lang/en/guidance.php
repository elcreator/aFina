<?php

/** Help beside settings and its worked examples (Guidance\SettingHelps). Follows docs/wording.md. */
return [
    'why' => 'Why it matters',
    'choices' => 'What each choice does',
    'advice' => 'For an adviser:',
    'consequences' => 'If you change it later:',
    'later' => 'Not sure yet?',
    'later_default' => 'Leave the page without saving and every setting stays as it is. Take the question above to your accountant first.',
    'related' => 'Look at these together:',
    'choice_yes' => 'Checked',
    'choice_no' => 'Not checked',
    'notice_link' => 'About examples and settings',

    'examples_question' => 'How do tax, invoice dates, refunds and provider fees work out? Worked examples',
    'examples_why' => 'Four made-up cases to compare with your own. They change nothing and fill in no setting.',
    'example_rate' => 'Example with a made-up rate of :rate % and made-up amounts. It does not say which rate applies to your sales.',
    'example_amounts' => 'Example with made-up amounts.',

    'pricing_inclusive' => 'A price of :gross that includes tax contains :tax tax and :net without tax. The customer pays :gross.',
    'pricing_exclusive' => 'A price of :net without tax gets :tax tax on top. The customer pays :gross.',
    'pricing_rounding' => 'Amounts are rounded to the smallest unit of the currency, :unit; a half is rounded up.',
    'pricing_ask' => 'Ask your accountant which rate applies to what you sell and where you sell it.',

    'invoicing_case' => 'An order of :amount is placed on day 1, paid on day 3 and shipped on day 5.',
    'invoicing_ordered' => 'Invoice when ordered: it is dated day 1 and :amount is open until day 3. If the customer never pays, the invoice has to be voided or corrected.',
    'invoicing_paid' => 'Invoice when paid: it is dated day 3 with :amount already received. An unpaid order has no invoice.',
    'invoicing_shipped' => 'Invoice when shipped: it is dated day 5. The :amount received on day 3 has no invoice for two days.',
    'invoicing_ask' => 'Ask your accountant on which day to issue the invoice and record the tax, and whether a payment before delivery needs its own document.',

    'refund_sale' => 'The customer paid :gross: :net without tax and :tax tax.',
    'refund_part' => 'A refund of :gross gives back :net without tax and :tax tax.',
    'refund_left' => 'Of the sale, :gross is left: :net without tax and :tax tax.',
    'refund_ask' => 'The refund moves the money. Ask your accountant which document corrects the invoice, and in which period.',

    'accounts_case' => 'A customer pays :amount. The payment provider keeps a fee of :fee and sends :payout to the bank.',
    'accounts_bank' => 'Payment method mapped to the bank account: the books show :amount, the bank statement :payout. The fee of :fee is the difference to explain.',
    'accounts_clearing' => 'Payment method mapped to a clearing account of the provider: :amount goes in, the payout of :payout and the fee of :fee go out, and :zero is left.',
    'accounts_ask' => 'Ask your accountant which account to use for each payment method and for the fees.',
];
