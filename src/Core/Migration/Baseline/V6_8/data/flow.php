<?php declare(strict_types=1);

/**
 * The default flows with their sequences. A sequence references its parent by the index in the list of sequences.
 */
return [
    [
        'name' => 'Guest account registered with double opt-in',
        'event_name' => 'checkout.customer.double_opt_in_guest_order',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:guest_order.double_opt_in',
                    'mailTemplateTypeId' => '@mail_template_type:guest_order.double_opt_in',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Customer account registered with double opt-in',
        'event_name' => 'checkout.customer.double_opt_in_registration',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:customer_register.double_opt_in',
                    'mailTemplateTypeId' => '@mail_template_type:customer_register.double_opt_in',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Customer account registered',
        'event_name' => 'checkout.customer.register',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:customer_register',
                    'mailTemplateTypeId' => '@mail_template_type:customer_register',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Order payment method changed',
        'event_name' => 'checkout.order.payment_method.changed',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'replyTo' => null,
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order.payment_method.changed',
                    'documentTypeIds' => [],
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Order placed',
        'event_name' => 'checkout.order.placed',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_confirmation_mail',
                    'mailTemplateTypeId' => '@mail_template_type:order_confirmation_mail',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Contact form sent',
        'event_name' => 'contact_form.send',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:contact_form',
                    'mailTemplateTypeId' => '@mail_template_type:contact_form',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Customer group registration request accepted',
        'event_name' => 'customer.group.registration.accepted',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:customer.group.registration.accepted',
                    'mailTemplateTypeId' => '@mail_template_type:customer.group.registration.accepted',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Customer group registration request declined',
        'event_name' => 'customer.group.registration.declined',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:customer.group.registration.declined',
                    'mailTemplateTypeId' => '@mail_template_type:customer.group.registration.declined',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Customer password changed',
        'event_name' => 'customer.password.changed',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:customer.password.changed',
                    'documentTypeIds' => [],
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Customer requests new password',
        'event_name' => 'customer.recovery.request',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:customer.recovery.request',
                    'mailTemplateTypeId' => '@mail_template_type:customer.recovery.request',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Newsletter sign-up confirmed',
        'event_name' => 'newsletter.confirm',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:newsletterRegister',
                    'mailTemplateTypeId' => '@mail_template_type:newsletterRegister',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Newsletter sign-up registered',
        'event_name' => 'newsletter.register',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:newsletterDoubleOptIn',
                    'mailTemplateTypeId' => '@mail_template_type:newsletterDoubleOptIn',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Review form sent',
        'event_name' => 'review_form.send',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'admin',
                    ],
                    'mailTemplateId' => '@mail_template:review_form',
                    'documentTypeIds' => [],
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'id' => '019c6fc3c6827002b7a0bc3924a077b8',
        'name' => 'Online revocation request sent',
        'event_name' => 'revocation_request.sent',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'replyTo' => null,
                    'recipient' => [
                        'data' => [],
                        'type' => 'revocationRequestCustomerFormMail',
                    ],
                    'mailTemplateId' => '@mail_template:revocation_request.customer',
                    'documentTypeIds' => [],
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'replyTo' => null,
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:revocation_request.merchant',
                    'documentTypeIds' => [],
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Order enters status cancelled',
        'event_name' => 'state_enter.order.state.cancelled',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order.state.cancelled',
                    'mailTemplateTypeId' => '@mail_template_type:order.state.cancelled',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Order enters status completed',
        'event_name' => 'state_enter.order.state.completed',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order.state.completed',
                    'mailTemplateTypeId' => '@mail_template_type:order.state.completed',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Order enters status in progress',
        'event_name' => 'state_enter.order.state.in_progress',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order.state.in_progress',
                    'mailTemplateTypeId' => '@mail_template_type:order.state.in_progress',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Shipment enters status cancelled',
        'event_name' => 'state_enter.order_delivery.state.cancelled',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_delivery.state.cancelled',
                    'mailTemplateTypeId' => '@mail_template_type:order_delivery.state.cancelled',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Shipment enters status returned',
        'event_name' => 'state_enter.order_delivery.state.returned',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_delivery.state.returned',
                    'mailTemplateTypeId' => '@mail_template_type:order_delivery.state.returned',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Shipment enters status partially returned',
        'event_name' => 'state_enter.order_delivery.state.returned_partially',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_delivery.state.returned_partially',
                    'mailTemplateTypeId' => '@mail_template_type:order_delivery.state.returned_partially',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Shipment enters status shipped',
        'event_name' => 'state_enter.order_delivery.state.shipped',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_delivery.state.shipped',
                    'mailTemplateTypeId' => '@mail_template_type:order_delivery.state.shipped',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Shipment enters status partially shipped',
        'event_name' => 'state_enter.order_delivery.state.shipped_partially',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_delivery.state.shipped_partially',
                    'mailTemplateTypeId' => '@mail_template_type:order_delivery.state.shipped_partially',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Payment enters status authorized',
        'event_name' => 'state_enter.order_transaction.state.authorized',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_transaction.state.authorized',
                    'documentTypeIds' => [],
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Payment enters status cancelled',
        'event_name' => 'state_enter.order_transaction.state.cancelled',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_transaction.state.cancelled',
                    'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.cancelled',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Payment enters status chargeback',
        'event_name' => 'state_enter.order_transaction.state.chargeback',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_transaction.state.chargeback',
                    'documentTypeIds' => [],
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'id' => '0accf0ae04844231af7e785e8dc94f65',
        'name' => 'Payment enters status failed',
        'event_name' => 'state_enter.order_transaction.state.failed',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'replyTo' => null,
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_transaction.state.failed',
                    'documentTypeIds' => [],
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Payment enters status open',
        'event_name' => 'state_enter.order_transaction.state.open',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_transaction.state.open',
                    'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.open',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Deliver ordered product downloads',
        'event_name' => 'state_enter.order_transaction.state.paid',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'config' => [],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
                'rule' => 'Shopping cart / Order with digital products',
            ],
            [
                'action_name' => 'action.grant.download.access',
                'config' => [
                    'value' => true,
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 1,
                'parent' => 0,
            ],
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:downloads_delivery',
                    'documentTypeIds' => [],
                ],
                'position' => 2,
                'display_group' => 1,
                'true_case' => 1,
                'parent' => 0,
            ],
        ],
    ],
    [
        'name' => 'Payment enters status paid',
        'event_name' => 'state_enter.order_transaction.state.paid',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_transaction.state.paid',
                    'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.paid',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Payment enters status partially paid',
        'event_name' => 'state_enter.order_transaction.state.paid_partially',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_transaction.state.paid_partially',
                    'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.paid_partially',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Payment enters status refunded',
        'event_name' => 'state_enter.order_transaction.state.refunded',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_transaction.state.refunded',
                    'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.refunded',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Payment enters status partially refunded',
        'event_name' => 'state_enter.order_transaction.state.refunded_partially',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_transaction.state.refunded_partially',
                    'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.refunded_partially',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Payment enters status reminder sent',
        'event_name' => 'state_enter.order_transaction.state.reminded',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_transaction.state.reminded',
                    'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.reminded',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'Payment enters status unconfirmed',
        'event_name' => 'state_enter.order_transaction.state.unconfirmed',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:order_transaction.state.unconfirmed',
                    'documentTypeIds' => [],
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
    [
        'name' => 'User recovery request sent',
        'event_name' => 'user.recovery.request',
        'priority' => 1,
        'invalid' => 0,
        'active' => 1,
        'sequences' => [
            [
                'action_name' => 'action.mail.send',
                'config' => [
                    'recipient' => [
                        'data' => [],
                        'type' => 'default',
                    ],
                    'mailTemplateId' => '@mail_template:user.recovery.request',
                    'mailTemplateTypeId' => '@mail_template_type:user.recovery.request',
                ],
                'position' => 1,
                'display_group' => 1,
                'true_case' => 0,
            ],
        ],
    ],
];
