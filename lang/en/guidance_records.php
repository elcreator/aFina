<?php

/**
 * The texts of Guidance\KernelGuidance. Follows docs/wording.md. The meaning of a released text never changes: a changed
 * rule gets a key of its own with the next version (docs/guidance.md), so no translation outlives its rule.
 */
return [
    'invoice_title' => 'When the invoice is made out',
    'invoice_question' => 'Which of my sales need an invoice, from which day is its period counted, and does the setting of my invoicing service keep to it?',
    'invoice_product' => 'aFina makes out no invoice and computes no deadline. The package of your invoicing service makes the invoice out when its settings say so. aFina watches only the deadlines a package records.',
    'invoice_example' => 'An order is placed on 1 March, supplied on 5 March and paid on 9 March. The period is counted from 5 March.',

    'sk_invoice_who' => 'A VAT payer makes out an invoice for goods or services supplied in Slovakia to another taxable person, or to a legal person that is not one (§ 72(1)(a)).',
    'sk_invoice_15_days' => 'The invoice is made out within 15 days from the day the goods or the service were supplied (§ 73(1)(a)).',
    'sk_e_invoice_15_days' => 'Where the invoice has to be an electronic one, it is made out within 15 days from the day of supply (§ 85o(6)(a)). § 85o(2) and (3) name these sales.',
    'sk_invoice_10_days' => 'The invoice is made out within ten days from the day the goods or the service were supplied (§ 73(1)(a) in the text from 1 July 2030).',

    'cz_invoice_who' => 'A VAT payer makes out a tax document for goods or services supplied to a taxable person, or to a legal person that is not one, except for supplies exempt without the right to deduct (§ 28(1)(a)).',
    'cz_invoice_15_days' => 'The tax document is made out within 15 days from the day on which the duty to declare the tax or the supply arose (§ 28(8)).',
    'cz_supply_day' => 'Without an earlier payment that is the day of the taxable supply (§ 20a(1)): for goods the day they are delivered, for a service the day it is provided or the day the tax document is made out, whichever comes first (§ 21(1)(a) and (3)).',

    'correction_title' => 'How a refund or a return is corrected',
    'correction_question' => 'Which event decides the correction when I refund an order, which document do I need, and by which day is it made out?',
    'correction_product' => 'A refund in aFina gives the money back. By itself it corrects no document. Whether your invoicing service makes out a correction depends on its package and settings.',
    'correction_example_month' => 'Goods come back on 10 March and the money is paid back on 20 April. Counted by the return, the period starts at the end of March; counted by the payment, at the end of April. Ask which of the two decides.',
    'correction_example_day' => 'Goods come back on 10 March and the money is paid back on 20 April. The period is counted from 10 March if the return decides, and from 20 April if the payment does. Ask which of the two it is.',

    'sk_correction_when' => 'The tax base is corrected when a supply is cancelled or goods are returned, in full or in part, and when the price changes (§ 25(1)). A repayment of money by itself is not in that list.',
    'sk_correction_15_days' => 'The corrective invoice is made out within 15 days from the end of the calendar month in which the event that decides the correction happened (§ 73(1)(e)).',
    'sk_e_correction_15_days' => 'The correction of a mandatory electronic invoice has the same period: 15 days from the end of that month (§ 85o(6)(c)).',
    'sk_correction_10_days' => 'The corrective invoice is made out within ten days from the day on which the event that decides the correction happened (§ 73(1)(e) in the text from 1 July 2030). The end of the month no longer counts.',

    'cz_correction_when' => 'A VAT payer corrects the tax base when something happens after the day of the taxable supply that changes it (§ 42(1)(a)).',
    'cz_correction_15_days' => 'A corrective tax document is made out, with reasonable effort to get it to the customer, within 15 days from the day of the facts that decide the correction (§ 42(3)(a) and (5)). Where no tax document was due, or the customer is not known well enough, the correction goes into the VAT records instead (§ 42(4)(b)).',

    'limit_advance' => 'A payment received before the supply; it has rules of its own.',
    'limit_sales' => 'Sales to consumers, distance sales, sales to other countries, exempt sales, summary invoices and cash register receipts.',
    'limit_correction_advance' => 'An advance that is paid back before the supply.',
    'limit_correction_cases' => 'Sales without an invoice, sales to other countries, unpaid debts and insolvency.',
    'limit_sk_e_invoice' => 'Whether a sale falls under mandatory e-invoicing, and the form and delivery of the e-invoice.',
    'limit_sk_correction_2026' => 'The form of a correction of an invoice for a supply until 31 December 2026 (§ 85o(22)).',
    'limit_sk_2030' => 'Changes to the text from 1 July 2030 that are published after the sources were read.',
    'limit_sk_correction_2030' => 'Corrections of invoices for supplies until 30 June 2030, which may follow the earlier conditions (§ 85o(23)).',
];
