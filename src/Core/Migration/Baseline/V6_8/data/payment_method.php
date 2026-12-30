<?php declare(strict_types=1);

/**
 * The payment methods indexed by their technical name.
 */
return [
    'payment_cashpayment' => [
        'handler_identifier' => 'Shopware\\Core\\Checkout\\Payment\\Cart\\PaymentHandler\\CashPayment',
        'position' => 1,
        'active' => 1,
        'after_order_enabled' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Cash on delivery',
                'description' => 'Payment upon receipt of goods.',
            ],
            'de-DE' => [
                'name' => 'Nachnahme',
                'description' => 'Zahlung bei Erhalt der Ware.',
            ],
        ],
    ],
    'payment_prepayment' => [
        'handler_identifier' => 'Shopware\\Core\\Checkout\\Payment\\Cart\\PaymentHandler\\PrePayment',
        'position' => 2,
        'active' => 1,
        'after_order_enabled' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Paid in advance',
                'description' => 'Pay in advance and get your order afterwards',
            ],
            'de-DE' => [
                'name' => 'Vorkasse',
                'description' => 'Sie zahlen einfach vorab und erhalten die Ware bequem und günstig bei Zahlungseingang nach Hause geliefert.',
            ],
        ],
    ],
    'payment_debitpayment' => [
        'handler_identifier' => 'Shopware\\Core\\Checkout\\Payment\\Cart\\PaymentHandler\\DebitPayment',
        'position' => 4,
        'active' => 0,
        'after_order_enabled' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Direct Debit',
                'description' => 'Pre-authorized payment, funds are withdrawn directly from the debited account.',
            ],
            'de-DE' => [
                'name' => 'Lastschrift',
                'description' => 'Vorab autorisierte Zahlungsvereinbarung, Zahlungen werden direkt vom zu belastenden Konto abgebucht.',
            ],
        ],
    ],
    'payment_invoicepayment' => [
        'handler_identifier' => 'Shopware\\Core\\Checkout\\Payment\\Cart\\PaymentHandler\\InvoicePayment',
        'position' => 5,
        'active' => 1,
        'after_order_enabled' => 1,
        'translations' => [
            'en-GB' => [
                'name' => 'Invoice',
                'description' => 'Payment by invoice. Shopware provides automatic invoicing for all customers on orders after the first. This is to avoid defaults on payment.',
            ],
            'de-DE' => [
                'name' => 'Rechnung',
                'description' => 'Sie zahlen einfach und bequem auf Rechnung. Shopware bietet z.B. auch die Möglichkeit, Rechnungen automatisiert erst ab der 2. Bestellung für Kunden zur Verfügung zu stellen, um Zahlungsausfälle zu vermeiden.',
            ],
        ],
    ],
];
