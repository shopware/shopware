<?php declare(strict_types=1);

/**
 * The default mail templates indexed by the technical name of their type.
 */
return [
    'newsletterDoubleOptIn' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Newsletter',
                'description' => '',
                'content_html' => '<h3>Hello {{ newsletterRecipient.firstName }} {{ newsletterRecipient.lastName }}</h3>
                <p>Thank you for your interest in our newsletter!</p>
                <p>In order to prevent misuse of your email address, we have sent you this confirmation email. Confirm that you wish to receive the newsletter regularly by clicking <a href="{{ url }}">here</a>.</p>
                <p>If you have not subscribed to the newsletter, please ignore this email.</p>
        ',
                'content_plain' => 'Hello {{ newsletterRecipient.firstName }} {{ newsletterRecipient.lastName }}

                Thank you for your interest in our newsletter!

                In order to prevent misuse of your email address, we have sent you this confirmation email. Confirm that you wish to receive the newsletter regularly by clicking on the link: {{ url }}

                If you have not subscribed to the newsletter, please ignore this email.
        ',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Newsletter',
                'description' => '',
                'content_html' => '<h3>Hallo {{ newsletterRecipient.firstName }} {{ newsletterRecipient.lastName }}</h3>
                <p>Schön, dass Sie sich für unseren Newsletter interessieren!</p>
                <p>Um einem Missbrauch Ihrer E-Mail-Adresse vorzubeugen, haben wir Ihnen diese Bestätigungsmail gesendet. Bestätigen Sie, dass Sie den Newsletter regelmäßig erhalten wollen, indem Sie <a href="{{ url }}">hier</a> klicken.</p>
                <p>Sollten Sie den Newsletter nicht angefordert haben, ignorieren Sie diese E-Mail.</p>
        ',
                'content_plain' => 'Hallo {{ newsletterRecipient.firstName }} {{ newsletterRecipient.lastName }}

                Schön, dass Sie sich für unseren Newsletter interessieren!

                Um einem Missbrauch Ihrer E-Mail-Adresse vorzubeugen, haben wir Ihnen diese Bestätigungsmail gesendet. Bestätigen Sie, dass Sie den Newsletter regelmäßig erhalten wollen, indem Sie auf den folgenden Link klicken: {{ url }}

                Sollten Sie den Newsletter nicht angefordert haben, ignorieren Sie diese E-Mail.
        ',
            ],
        ],
    ],
    'newsletterRegister' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Register',
                'description' => '',
                'content_html' => '<h3>Hello {{ newsletterRecipient.firstName }} {{ newsletterRecipient.lastName }}</h3>
                <p>thank you very much for your registration.</p>
                <p>You have successfully subscribed to our newsletter.</p>
        ',
                'content_plain' => 'Hello {{ newsletterRecipient.firstName }} {{ newsletterRecipient.lastName }}

                thank you very much for your registration.

                You have successfully subscribed to our newsletter.
        ',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Register',
                'description' => '',
                'content_html' => '<h3>Hallo {{ newsletterRecipient.firstName }} {{ newsletterRecipient.lastName }}</h3>
                <p>vielen Dank für Ihre Anmeldung.</p>
                <p>Sie haben sich erfolgreich zu unserem Newsletter angemeldet.</p>
        ',
                'content_plain' => 'Hallo {{ newsletterRecipient.firstName }} {{ newsletterRecipient.lastName }}

                vielen Dank für Ihre Anmeldung.

                Sie haben sich erfolgreich zu unserem Newsletter angemeldet.
        ',
            ],
        ],
    ],
    'order_confirmation_mail' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Order confirmation',
                'description' => '',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Bestellbestätigung',
                'description' => '',
            ],
        ],
    ],
    'customer_register' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Your sign-up with {{ salesChannel.translated.name }}',
                'description' => 'Registration confirmation',
                'content_html' => '<div style="font-family:arial; font-size:12px;">
            <p>
                {{ customer.salutation.translated.letterName }} {{ customer.firstName }} {{ customer.lastName }},<br/>
                <br/>
                thank you for your signing up with our Shop.<br/>
                You will gain access via the email address <strong>{{ customer.email }}</strong> and the password you have chosen.<br/>
                You can change your password anytime.
            </p>
        </div>',
                'content_plain' => '{{ customer.salutation.translated.letterName }} {{customer.firstName}} {{ customer.lastName }},

                thank you for your signing up with our Shop.
                You will gain access via the email address {{ customer.email }} and the password you have chosen.
                You can change your password anytime.
        ',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Deine Registrierung bei {{ salesChannel.translated.name }}',
                'description' => 'Registrierungsbestätigung',
                'content_html' => '<div style="font-family:arial; font-size:12px;">
            <p>
                {{ customer.salutation.translated.letterName }} {{customer.firstName}} {{ customer.lastName }},<br/>
                <br/>
                vielen Dank für Ihre Anmeldung in unserem Shop.<br/>
                Sie erhalten Zugriff über Ihre E-Mail-Adresse <strong>{{ customer.email }}</strong> und dem von Ihnen gewählten Kennwort.<br/>
                Sie können Ihr Kennwort jederzeit nachträglich ändern.
            </p>
        </div>',
                'content_plain' => '{{ customer.salutation.translated.letterName }} {{customer.firstName}} {{ customer.lastName }},

                vielen Dank für Ihre Anmeldung in unserem Shop.
                Sie erhalten Zugriff über Ihre E-Mail-Adresse {{ customer.email }} und dem von Ihnen gewählten Kennwort.
                Sie können Ihr Kennwort jederzeit nachträglich ändern.
',
            ],
        ],
    ],
    'password_change' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Password reset - {{ salesChannel.translated.name }}',
                'description' => 'Password reset request',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Password zurücksetzen - {{ salesChannel.translated.name }}',
                'description' => 'Anfrage zum Zurücksetzen des Passworts',
            ],
        ],
    ],
    'customer_group_change_accept' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Your merchant account has been unlocked - {{ salesChannel.translated.name }}',
                'description' => 'Customer Group Change accepted',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Ihr Händleraccount wurde freigeschaltet - {{ salesChannel.translated.name }}',
                'description' => 'Kundengruppenwechsel freigeschaltet',
            ],
        ],
    ],
    'customer_group_change_reject' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Your trader account has not been accepted - {{ salesChannel.translated.name }}',
                'description' => 'Customer Group Change rejected',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Ihr Händleraccountantrag wurde abgelehnt - {{ salesChannel.translated.name }}',
                'description' => 'Kundengruppenwechsel abgelehnt',
            ],
        ],
    ],
    'user.recovery.request' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => 'Shopware Administration',
                'subject' => 'Password recovery',
                'description' => '',
                'content_html' => '<div style="font-family:arial; font-size:12px;">
    <p>
        Dear {{ userRecovery.user.firstName }} {{ userRecovery.user.lastName }},<br/>
        <br/>
        there has been a request to reset your password.
        Please confirm the link below to specify a new password.<br/>
        <br/>
        <a href="{{ resetUrl }}">Reset password</a><br/>
        <br/>
        This link is valid for the next 30 minutes. After that you have to request a new confirmation link.<br/>
        If you do not want to reset your password, please ignore this email. No changes will be made.
    </p>
</div>',
                'content_plain' => '        Dear {{ userRecovery.user.firstName }} {{ userRecovery.user.lastName }},

        there has been a request to reset your password.
        Please confirm the link below to specify a new password.

        Reset password: {{ resetUrl }}

        This link is valid for the next 30 minutes. After that you have to request a new confirmation link.
        If you do not want to reset your password, please ignore this email. No changes will be made.',
            ],
            'de-DE' => [
                'sender_name' => 'Shopware Administration',
                'subject' => 'Password-Wiederherstellung',
                'description' => '',
                'content_html' => '<div style="font-family:arial; font-size:12px;">
    <p>
        Hallo {{ userRecovery.user.firstName }} {{ userRecovery.user.lastName }},<br/>
        <br/>
        es wurde eine Anfrage gestellt, um Ihr Passwort zurück zu setzen.
        Bitte bestätigen Sie den unten stehenden Link, um ein neues Passwort zu definieren.<br/>
        <br/>
        <a href="{{ resetUrl }}">Passwort zurücksetzen</a><br/>
        <br/>
        Dieser Link ist nur für die nächsten 30 Minuten gültig. Danach muss das Zurücksetzen des Passwortes erneut beantragt werden.
        Falls Sie Ihr Passwort nicht zurücksetzen möchten, ignorieren Sie diese E-Mail - es wird dann keine Änderung vorgenommen.
    </p>
</div>',
                'content_plain' => '        Hallo {{ userRecovery.user.firstName }} {{ userRecovery.user.lastName }},

        es wurde eine Anfrage gestellt, um Ihr Passwort zurück zu setzen.
        Bitte bestätigen Sie den unten stehenden Link, um ein neues Passwort zu definieren.

        Passwort zurücksetzen: {{ resetUrl }}

        Dieser Link ist nur für die nächsten 30 Minuten gültig. Danach muss das Zurücksetzen des Passwortes erneut beantragt werden.
        Falls Sie Ihr Passwort nicht zurücksetzen möchten, ignorieren Sie diese E-Mail - es wird dann keine Änderung vorgenommen.',
            ],
        ],
    ],
    'contact_form' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Contact form received - {{ salesChannel.translated.name }}',
                'description' => 'Contact form received',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Kontaktanfrage erhalten - {{ salesChannel.translated.name }}',
                'description' => 'Kontaktanfrage erhalten',
            ],
        ],
    ],
    'customer.recovery.request' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ shopName }}',
                'subject' => 'Password recovery',
                'description' => '',
            ],
            'de-DE' => [
                'sender_name' => '{{ shopName }}',
                'subject' => 'Password-Wiederherstellung',
                'description' => '',
            ],
        ],
    ],
    'order_delivery.state.shipped_partially' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order_delivery.state.returned_partially' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order_delivery.state.returned' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order_delivery.state.cancelled' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order_delivery.state.shipped' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order.state.open' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order.state.in_progress' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order.state.completed' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order.state.cancelled' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order_transaction.state.refunded_partially' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order_transaction.state.reminded' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Payment reminder for your order with {{ salesChannel.translated.name }}',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Zahlungserinnerung für Ihre Bestellung bei {{ salesChannel.translated.name }}',
            ],
        ],
    ],
    'order_transaction.state.open' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order_transaction.state.paid' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order_transaction.state.cancelled' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order_transaction.state.refunded' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order_transaction.state.paid_partially' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'customer_register.double_opt_in' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Please confirm your sign-up with {{ salesChannel.translated.name }}',
                'description' => 'Registration confirmation',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Bitte bestätigen Sie Ihre Anmeldung bei {{ salesChannel.translated.name }}',
                'description' => 'Anmeldebestätigung',
            ],
        ],
    ],
    'guest_order.double_opt_in' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Please confirm your email address at {{ salesChannel.translated.name }}',
                'description' => 'Email confirmation at guest orders',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Bitte bestätigen Sie Ihre E-Mail-Adresse bei {{ salesChannel.translated.name }}',
                'description' => 'Anmeldebestätigung bei Gastbestellungen',
            ],
        ],
    ],
    'customer.group.registration.accepted' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => 'Shop',
                'subject' => 'Customer Group Registration Accepted',
                'description' => '',
            ],
            'de-DE' => [
                'sender_name' => 'Shop',
                'subject' => 'Kunden Gruppen Registrierung Akzeptiert',
                'description' => '',
            ],
        ],
    ],
    'customer.group.registration.declined' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => 'Shop',
                'subject' => 'Customer Group Registration Declined',
                'description' => '',
            ],
            'de-DE' => [
                'sender_name' => 'Shop',
                'subject' => 'Kunden Gruppen Registrierung Abgelehnt',
                'description' => '',
            ],
        ],
    ],
    'invoice_mail' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'delivery_mail' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'credit_note_mail' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'cancellation_mail' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'downloads_delivery' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Your downloads from {{ salesChannel.translated.name }} are ready',
                'description' => 'Shopware Default Template',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Ihre Dateien von {{ salesChannel.translated.name }} stehen bereit',
                'description' => 'Shopware Default Template',
            ],
        ],
    ],
    'review_form' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New product review',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neue Produktbewertung',
            ],
        ],
    ],
    'order_transaction.state.authorized' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order_transaction.state.chargeback' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'order_transaction.state.unconfirmed' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'New document for your order',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Neues Dokument für Ihre Bestellung',
            ],
        ],
    ],
    'customer.password.changed' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Customer password changed',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Kunden-Passwort geändert',
            ],
        ],
    ],
    'revocation_request.merchant' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Revocation request received',
                'description' => 'Received revocation request from customer',
                'content_plain' => 'New revocation request for the contract with the number {{ revocationRequestFormData.contractNumber }}.

Further information:
First name: {{ revocationRequestFormData.firstName }}
Last name: {{ revocationRequestFormData.lastName }}
Email address: {{ revocationRequestFormData.email }}
Contract number (order number, subscription number, ...): {{ revocationRequestFormData.contractNumber }}
{% if revocationRequestFormData.comment %}
Comment: {{ revocationRequestFormData.comment }}
{% endif %}

The form was submitted at {{ revocationRequestFormData.submitTime|format_datetime(\'medium\', \'short\', locale=\'en-GB\') }}.
',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Widerrufsantrag erhalten',
                'description' => 'Widerrufsantrag vom Kunden erhalten',
                'content_plain' => 'Neuer Widerrufsantrag für den Vertrag mit der Nummer {{ revocationRequestFormData.contractNumber }}.

Weitere Informationen:
Vorname: {{ revocationRequestFormData.firstName }}
Nachname: {{ revocationRequestFormData.lastName }}
E-Mail-Adresse: {{ revocationRequestFormData.email }}
Vertragsnummer (Bestellnummer, Abonnementnummer, ...): {{ revocationRequestFormData.contractNumber }}
{% if revocationRequestFormData.comment %}
Kommentar: {{ revocationRequestFormData.comment }}
{% endif %}

Das Formular wurde am {{ revocationRequestFormData.submitTime|format_datetime(\'medium\', \'short\', locale=\'de-DE\') }} eingereicht.
',
            ],
        ],
    ],
    'revocation_request.customer' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Revocation request sent',
                'description' => 'Confirmation receipt of customers revocation request',
                'content_plain' => 'We have received your revocation request for the contract with the number {{ revocationRequestFormData.contractNumber }}.

Further information:
First name: {{ revocationRequestFormData.firstName }}
Last name: {{ revocationRequestFormData.lastName }}
Email address: {{ revocationRequestFormData.email }}
Contract number (order number, subscription number, ...): {{ revocationRequestFormData.contractNumber }}
{% if revocationRequestFormData.comment %}
Comment: {{ revocationRequestFormData.comment }}
{% endif %}

The form was submitted at {{ revocationRequestFormData.submitTime|format_datetime(\'medium\', \'short\', locale=\'en-GB\') }}.
',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Widerrufsantrag gesendet',
                'description' => 'Empfangsbestätigung für Widerrufsantrag des Kunden',
                'content_plain' => 'Wir haben Ihren Widerrufsantrag für den Vertrag mit der Nummer {{ revocationRequestFormData.contractNumber }} erhalten.

Weitere Informationen:
Vorname: {{ revocationRequestFormData.firstName }}
Nachname: {{ revocationRequestFormData.lastName }}
E-Mail-Adresse: {{ revocationRequestFormData.email }}
Vertragsnummer (Bestellnummer, Abonnementnummer, ...): {{ revocationRequestFormData.contractNumber }}
{% if revocationRequestFormData.comment %}
Kommentar: {{ revocationRequestFormData.comment }}
{% endif %}

Das Formular wurde am {{ revocationRequestFormData.submitTime|format_datetime(\'medium\', \'short\', locale=\'de-DE\') }} eingereicht.
',
            ],
        ],
    ],
    'order.payment_method.changed' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Payment method changed',
                'description' => 'Confirmation of payment method change',
                'content_plain' => '{{ order.orderCustomer.salutation.translated.letterName|default(\'Hello\') }} {{ order.orderCustomer.displayName|default(order.orderCustomer.firstName ~ \' \' ~ order.orderCustomer.lastName) }},

We confirm that the payment method for your order has been successfully changed.

Order number: {{ order.orderNumber }}
New payment method: {{ order.transactions.last.paymentMethod.translated.name }}

Your order will now be processed using the selected payment method.

If you have any questions, do not hesitate to contact us.',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Zahlungsart geändert',
                'description' => 'Bestätigung der Änderung der Zahlungsmethode',
                'content_plain' => '{{ order.orderCustomer.salutation.translated.letterName|default(\'Hallo\') }} {{ order.orderCustomer.displayName|default(order.orderCustomer.firstName ~ \' \' ~ order.orderCustomer.lastName) }},

wir bestätigen, dass die Zahlungsart für Ihre Bestellung erfolgreich geändert wurde.

Bestellnummer: {{ order.orderNumber }}
Neue Zahlungsart: {{ order.transactions.last.paymentMethod.translated.name }}

Ihre Bestellung wird nun mit der ausgewählten Zahlungsart weiter verarbeitet.

Für Rückfragen stehen wir Ihnen jederzeit gerne zur Verfügung.',
            ],
        ],
    ],
    'order_transaction.state.failed' => [
        'system_default' => 1,
        'translations' => [
            'en-GB' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'The payment for your order has failed',
                'description' => 'Payment status changed to failed',
            ],
            'de-DE' => [
                'sender_name' => '{{ salesChannel.translated.name }}',
                'subject' => 'Die Zahlung für Ihre Bestellung ist fehlgeschlagen',
                'description' => 'Der Zahlungsstatus hat sich auf fehlgeschlagen geändert',
            ],
        ],
    ],
];
