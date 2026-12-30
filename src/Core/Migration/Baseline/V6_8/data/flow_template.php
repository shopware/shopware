<?php declare(strict_types=1);

/**
 * The templates of the flow builder.
 */
return [
    [
        'name' => 'Contact form sent',
        'config' => [
            'eventName' => 'contact_form.send',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:contact_form',
                        'mailTemplateTypeId' => '@mail_template_type:contact_form',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Customer account registered',
        'config' => [
            'eventName' => 'checkout.customer.register',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:customer_register',
                        'mailTemplateTypeId' => '@mail_template_type:customer_register',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Customer account registered with double opt-in',
        'config' => [
            'eventName' => 'checkout.customer.double_opt_in_registration',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:customer_register.double_opt_in',
                        'mailTemplateTypeId' => '@mail_template_type:customer_register.double_opt_in',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Customer group registration request accepted',
        'config' => [
            'eventName' => 'customer.group.registration.accepted',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:customer.group.registration.accepted',
                        'mailTemplateTypeId' => '@mail_template_type:customer.group.registration.accepted',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Customer group registration request declined',
        'config' => [
            'eventName' => 'customer.group.registration.declined',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:customer.group.registration.declined',
                        'mailTemplateTypeId' => '@mail_template_type:customer.group.registration.declined',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Customer password changed',
        'config' => [
            'eventName' => 'customer.password.changed',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:customer.password.changed',
                        'mailTemplateTypeId' => '@mail_template_type:customer.password.changed',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Customer requests new password',
        'config' => [
            'eventName' => 'customer.recovery.request',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:customer.recovery.request',
                        'mailTemplateTypeId' => '@mail_template_type:customer.recovery.request',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Deliver ordered product downloads',
        'config' => [
            'eventName' => 'state_enter.order_transaction.state.paid',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [],
                    'ruleId' => '@rule:Shopping cart / Order with digital products',
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => null,
                    'displayGroup' => 1,
                ],
                [
                    'id' => '@id:2',
                    'config' => [
                        'value' => true,
                    ],
                    'ruleId' => null,
                    'parentId' => '@id:1',
                    'position' => 1,
                    'trueCase' => 1,
                    'actionName' => 'action.grant.download.access',
                    'displayGroup' => 1,
                ],
                [
                    'id' => '@id:3',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:downloads_delivery',
                        'documentTypeIds' => [],
                        'mailTemplateTypeId' => '@mail_template_type:downloads_delivery',
                    ],
                    'ruleId' => null,
                    'parentId' => '@id:1',
                    'position' => 2,
                    'trueCase' => 1,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Guest account registered with double opt-in',
        'config' => [
            'eventName' => 'checkout.customer.double_opt_in_guest_order',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:guest_order.double_opt_in',
                        'mailTemplateTypeId' => '@mail_template_type:guest_order.double_opt_in',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Newsletter sign-up confirmed',
        'config' => [
            'eventName' => 'newsletter.confirm',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:newsletterRegister',
                        'mailTemplateTypeId' => '@mail_template_type:newsletterRegister',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Newsletter sign-up registered',
        'config' => [
            'eventName' => 'newsletter.register',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:newsletterRegister',
                        'mailTemplateTypeId' => '@mail_template_type:newsletterRegister',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Order enters status authorized',
        'config' => [
            'eventName' => 'state_enter.order_transaction.state.authorized',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => '{"recipient": {"data": [], "type": "default"}, "mailTemplateId": "{@mail_template:order_transaction.state.authorized}", "documentTypeIds": []}',
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Order enters status cancelled',
        'config' => [
            'eventName' => 'state_enter.order.state.cancelled',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order.state.cancelled',
                        'mailTemplateTypeId' => '@mail_template_type:order.state.cancelled',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Order enters status chargeback',
        'config' => [
            'eventName' => 'state_enter.order_transaction.state.chargeback',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => '{"recipient": {"data": [], "type": "default"}, "mailTemplateId": "{@mail_template:order_transaction.state.chargeback}", "documentTypeIds": []}',
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Order enters status completed',
        'config' => [
            'eventName' => 'state_enter.order.state.completed',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order.state.completed',
                        'mailTemplateTypeId' => '@mail_template_type:order.state.completed',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Order enters status in progress',
        'config' => [
            'eventName' => 'state_enter.order.state.in_progress',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order.state.in_progress',
                        'mailTemplateTypeId' => '@mail_template_type:order.state.in_progress',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Order enters status unconfirmed',
        'config' => [
            'eventName' => 'state_enter.order_transaction.state.unconfirmed',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => '{"recipient": {"data": [], "type": "default"}, "mailTemplateId": "{@mail_template:order_transaction.state.unconfirmed}", "documentTypeIds": []}',
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Order placed',
        'config' => [
            'eventName' => 'checkout.order.placed',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_confirmation_mail',
                        'mailTemplateTypeId' => '@mail_template_type:order_confirmation_mail',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Payment enters status cancelled',
        'config' => [
            'eventName' => 'state_enter.order_transaction.state.cancelled',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_transaction.state.cancelled',
                        'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.cancelled',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Payment enters status failed',
        'config' => [
            'eventName' => 'state_enter.order_transaction.state.failed',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_transaction.state.failed',
                        'documentTypeIds' => [],
                        'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.failed',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Payment enters status open',
        'config' => [
            'eventName' => 'state_enter.order_transaction.state.open',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_transaction.state.open',
                        'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.open',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Payment enters status paid',
        'config' => [
            'eventName' => 'state_enter.order_transaction.state.paid',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_transaction.state.paid',
                        'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.paid',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Payment enters status partially paid',
        'config' => [
            'eventName' => 'state_enter.order_transaction.state.paid_partially',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_transaction.state.paid_partially',
                        'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.paid_partially',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Payment enters status partially refunded',
        'config' => [
            'eventName' => 'state_enter.order_transaction.state.refunded_partially',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_transaction.state.refunded_partially',
                        'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.refunded_partially',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Payment enters status refunded',
        'config' => [
            'eventName' => 'state_enter.order_transaction.state.refunded',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_transaction.state.refunded',
                        'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.refunded',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Payment enters status reminder sent',
        'config' => [
            'eventName' => 'state_enter.order_transaction.state.reminded',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_transaction.state.reminded',
                        'mailTemplateTypeId' => '@mail_template_type:order_transaction.state.reminded',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Shipment enters status cancelled',
        'config' => [
            'eventName' => 'state_enter.order_delivery.state.cancelled',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_delivery.state.cancelled',
                        'mailTemplateTypeId' => '@mail_template_type:order_delivery.state.cancelled',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Shipment enters status partially returned',
        'config' => [
            'eventName' => 'state_enter.order_delivery.state.returned_partially',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_delivery.state.returned_partially',
                        'mailTemplateTypeId' => '@mail_template_type:order_delivery.state.returned_partially',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Shipment enters status partially shipped',
        'config' => [
            'eventName' => 'state_enter.order_delivery.state.shipped_partially',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_delivery.state.shipped_partially',
                        'mailTemplateTypeId' => '@mail_template_type:order_delivery.state.shipped_partially',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Shipment enters status returned',
        'config' => [
            'eventName' => 'state_enter.order_delivery.state.returned',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_delivery.state.returned',
                        'mailTemplateTypeId' => '@mail_template_type:order_delivery.state.returned',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'Shipment enters status shipped',
        'config' => [
            'eventName' => 'state_enter.order_delivery.state.shipped',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:order_delivery.state.shipped',
                        'mailTemplateTypeId' => '@mail_template_type:order_delivery.state.shipped',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
    [
        'name' => 'User recovery request sent',
        'config' => [
            'eventName' => 'user.recovery.request',
            'sequences' => [
                [
                    'id' => '@id:1',
                    'config' => [
                        'recipient' => [
                            'data' => [],
                            'type' => 'default',
                        ],
                        'mailTemplateId' => '@mail_template:user.recovery.request',
                        'mailTemplateTypeId' => '@mail_template_type:user.recovery.request',
                    ],
                    'ruleId' => null,
                    'parentId' => null,
                    'position' => 1,
                    'trueCase' => 0,
                    'actionName' => 'action.mail.send',
                    'displayGroup' => 1,
                ],
            ],
            'description' => null,
            'customFields' => null,
        ],
    ],
];
