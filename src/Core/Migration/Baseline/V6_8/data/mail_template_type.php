<?php declare(strict_types=1);

/**
 * The mail template types indexed by their technical name.
 */
return [
    'customer_register' => [
        'available_entities' => [
            'customer' => 'customer',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Customer registration',
            ],
            'de-DE' => [
                'name' => 'Kunden-Registrierung',
            ],
        ],
    ],
    'newsletterDoubleOptIn' => [
        'available_entities' => [
            'newsletterRecipient' => 'newsletter_recipient',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Newsletter double opt-in',
            ],
            'de-DE' => [
                'name' => 'Newsletter Double-Opt-In',
            ],
        ],
    ],
    'newsletterRegister' => [
        'available_entities' => [
            'newsletterRecipient' => 'newsletter_recipient',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Newsletter registration',
            ],
            'de-DE' => [
                'name' => 'Newsletter-Registrierung',
            ],
        ],
    ],
    'order_confirmation_mail' => [
        'available_entities' => [
            'order' => 'order',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Order confirmation',
            ],
            'de-DE' => [
                'name' => 'Bestellbestätigung',
            ],
        ],
    ],
    'customer_group_change_accept' => [
        'available_entities' => [
            'customer' => 'customer',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Customer group change accepted',
            ],
            'de-DE' => [
                'name' => 'Kundengruppenwechsel akzeptiert',
            ],
        ],
    ],
    'customer_group_change_reject' => [
        'available_entities' => [
            'customer' => 'customer',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Customer group change rejected',
            ],
            'de-DE' => [
                'name' => 'Kundengruppenwechsel abgelehnt',
            ],
        ],
    ],
    'password_change' => [
        'available_entities' => [
            'customer' => 'customer',
            'resetUrl' => null,
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Password change request',
            ],
            'de-DE' => [
                'name' => 'Passwort Änderungsanfrage',
            ],
        ],
    ],
    'sepa_confirmation' => [
        'available_entities' => [
            'order' => 'order',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'SEPA authorization',
            ],
            'de-DE' => [
                'name' => 'SEPA-Autorisierung',
            ],
        ],
    ],
    'product_stock_warning' => [
        'available_entities' => [
            'product' => 'product',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Product stock warning',
            ],
            'de-DE' => [
                'name' => 'Lagerbestandshinweis',
            ],
        ],
    ],
    'order_delivery.state.returned_partially' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter delivery state: Open',
            ],
            'de-DE' => [
                'name' => 'Eintritt Lieferstatus: Offen',
            ],
        ],
    ],
    'order_delivery.state.shipped_partially' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter delivery state: Shipped (partially)',
            ],
            'de-DE' => [
                'name' => 'Eintritt Lieferstatus: Teilweise versandt',
            ],
        ],
    ],
    'order_delivery.state.returned' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter delivery state: Returned',
            ],
            'de-DE' => [
                'name' => 'Eintritt Lieferstatus: Retour',
            ],
        ],
    ],
    'order_delivery.state.shipped' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter delivery state: Shipped',
            ],
            'de-DE' => [
                'name' => 'Eintritt Lieferstatus: Versandt',
            ],
        ],
    ],
    'order_delivery.state.cancelled' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter delivery state: Cancelled',
            ],
            'de-DE' => [
                'name' => 'Eintritt Lieferstatus: Abgebrochen',
            ],
        ],
    ],
    'order_transaction.state.reminded' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter payment state: Reminded',
            ],
            'de-DE' => [
                'name' => 'Eintritt Zahlungsstatus: Erinnert',
            ],
        ],
    ],
    'order_transaction.state.refunded_partially' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter payment state: Refunded (partially)',
            ],
            'de-DE' => [
                'name' => 'Eintritt Zahlungsstatus: Teilweise erstattet',
            ],
        ],
    ],
    'order_transaction.state.cancelled' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter payment state: Cancelled',
            ],
            'de-DE' => [
                'name' => 'Eintritt Zahlungsstatus: Abgebrochen',
            ],
        ],
    ],
    'order_transaction.state.paid' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter payment state: Paid',
            ],
            'de-DE' => [
                'name' => 'Eintritt Zahlungsstatus: Bezahlt',
            ],
        ],
    ],
    'order_transaction.state.refunded' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter payment state: Refunded',
            ],
            'de-DE' => [
                'name' => 'Eintritt Zahlungsstatus: Erstattet',
            ],
        ],
    ],
    'order_transaction.state.paid_partially' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter payment state: Paid (partially)',
            ],
            'de-DE' => [
                'name' => 'Eintritt Zahlungsstatus: Teilweise bezahlt',
            ],
        ],
    ],
    'order_transaction.state.open' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter payment state: Open',
            ],
            'de-DE' => [
                'name' => 'Eintritt Zahlungsstatus: Offen',
            ],
        ],
    ],
    'order.state.open' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter order state: Open',
            ],
            'de-DE' => [
                'name' => 'Eintritt Bestellstatus: Offen',
            ],
        ],
    ],
    'order.state.in_progress' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter order state: In progress',
            ],
            'de-DE' => [
                'name' => 'Eintritt Bestellstatus: In Bearbeitung',
            ],
        ],
    ],
    'order.state.cancelled' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter order state: Cancelled',
            ],
            'de-DE' => [
                'name' => 'Eintritt Bestellstatus: Abgebrochen',
            ],
        ],
    ],
    'order.state.completed' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter order state: Done',
            ],
            'de-DE' => [
                'name' => 'Eintritt Bestellstatus: Abgeschlossen',
            ],
        ],
    ],
    'user.recovery.request' => [
        'available_entities' => [
            'userRecovery' => 'user_recovery',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'User password recovery',
            ],
            'de-DE' => [
                'name' => 'Benutzer Passwort Wiederherstellung',
            ],
        ],
    ],
    'contact_form' => [
        'available_entities' => [
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Contact form',
            ],
            'de-DE' => [
                'name' => 'Kontaktformular',
            ],
        ],
    ],
    'customer.recovery.request' => [
        'available_entities' => [
            'customerRecovery' => 'customer_recovery',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Customer password recovery',
            ],
            'de-DE' => [
                'name' => 'Benutzer Passwort Wiederherstellung',
            ],
        ],
    ],
    'customer_register.double_opt_in' => [
        'available_entities' => [
            'customer' => 'customer',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Double opt in registration',
            ],
            'de-DE' => [
                'name' => 'Double-Opt-In-Registrierung',
            ],
        ],
    ],
    'guest_order.double_opt_in' => [
        'available_entities' => [
            'customer' => 'customer',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Double opt in guest order',
            ],
            'de-DE' => [
                'name' => 'Double-Opt-In-Gast-Bestellung',
            ],
        ],
    ],
    'customer.group.registration.accepted' => [
        'available_entities' => [
            'customer' => 'customer',
            'customerGroup' => 'customer_group',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Customer Group Registration Accepted',
            ],
            'de-DE' => [
                'name' => 'Kunden Gruppen Registrierung Akzeptiert',
            ],
        ],
    ],
    'customer.group.registration.declined' => [
        'available_entities' => [
            'customer' => 'customer',
            'customerGroup' => 'customer_group',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Customer Group Registration Declined',
            ],
            'de-DE' => [
                'name' => 'Kunden Gruppen Registrierung Abgelehnt',
            ],
        ],
    ],
    'invoice_mail' => [
        'available_entities' => [
            'order' => 'order',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Invoice',
            ],
            'de-DE' => [
                'name' => 'Rechnung',
            ],
        ],
    ],
    'delivery_mail' => [
        'available_entities' => [
            'order' => 'order',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Delivery note',
            ],
            'de-DE' => [
                'name' => 'Versandbenachrichtigung',
            ],
        ],
    ],
    'credit_note_mail' => [
        'available_entities' => [
            'order' => 'order',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Credit note',
            ],
            'de-DE' => [
                'name' => 'Gutschrift',
            ],
        ],
    ],
    'cancellation_mail' => [
        'available_entities' => [
            'order' => 'order',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Cancellation invoice',
            ],
            'de-DE' => [
                'name' => 'Stornorechnung',
            ],
        ],
    ],
    'downloads_delivery' => [
        'available_entities' => [
            'order' => 'order',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Delivery of digital products',
            ],
            'de-DE' => [
                'name' => 'Versand digitaler Produkte',
            ],
        ],
    ],
    'review_form' => [
        'available_entities' => [
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Product review',
            ],
            'de-DE' => [
                'name' => 'Produktbewertung',
            ],
        ],
    ],
    'order_transaction.state.authorized' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter payment state: Authorized',
            ],
            'de-DE' => [
                'name' => 'Eintritt Zahlungsstatus: Autorisiert',
            ],
        ],
    ],
    'order_transaction.state.chargeback' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter payment state: Chargeback',
            ],
            'de-DE' => [
                'name' => 'Eintritt Zahlungsstatus: Rückbuchung',
            ],
        ],
    ],
    'order_transaction.state.unconfirmed' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
            'editOrderUrl' => null,
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter payment state: Unconfirmed',
            ],
            'de-DE' => [
                'name' => 'Eintritt Zahlungsstatus: Unbestätigt',
            ],
        ],
    ],
    'customer.password.changed' => [
        'available_entities' => [
            'customer' => 'customer',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Customer password changed',
            ],
            'de-DE' => [
                'name' => 'Kunden-Passwort geändert',
            ],
        ],
    ],
    'revocation_request.merchant' => [
        'available_entities' => [],
        'translations' => [
            'en-GB' => [
                'name' => 'Revocation request received',
            ],
            'de-DE' => [
                'name' => 'Widerrufsantrag erhalten',
            ],
        ],
    ],
    'revocation_request.customer' => [
        'available_entities' => [],
        'translations' => [
            'en-GB' => [
                'name' => 'Revocation request requested',
            ],
            'de-DE' => [
                'name' => 'Widerrufsantrag gestellt',
            ],
        ],
    ],
    'order.payment_method.changed' => [
        'available_entities' => [],
        'translations' => [
            'en-GB' => [
                'name' => 'Payment method changed',
            ],
            'de-DE' => [
                'name' => 'Zahlungsart geändert',
            ],
        ],
    ],
    'order_transaction.state.failed' => [
        'available_entities' => [
            'order' => 'order',
            'previousState' => 'state_machine_state',
            'newState' => 'state_machine_state',
            'salesChannel' => 'sales_channel',
        ],
        'translations' => [
            'en-GB' => [
                'name' => 'Enter payment state: Failed',
            ],
            'de-DE' => [
                'name' => 'Eintritt Zahlungsstatus: Fehlgeschlagen',
            ],
        ],
    ],
];
